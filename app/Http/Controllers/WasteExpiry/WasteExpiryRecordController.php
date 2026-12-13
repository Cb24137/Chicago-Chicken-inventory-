<?php

namespace App\Http\Controllers\WasteExpiry;

use App\Enums\WasteReason;
use App\Http\Controllers\Controller;
use App\Http\Requests\WasteExpiry\WasteExpiryRecordRequest;
use App\Http\Requests\WasteExpiry\WasteRecordFilterRequest;
use App\Models\InventoryItem;
use App\Models\WasteExpiryRecord;
use App\Services\WasteExpiry\WasteRecordService;
use App\Services\WasteExpiry\WasteSummaryService;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

// Module 4: waste and expiry records.
// M1: this controller only handles HTTP. Access rules are in
// WasteExpiryRecordPolicy, validation in the Form Requests, the business
// rules in WasteRecordService and the summary counts in WasteSummaryService.
class WasteExpiryRecordController extends Controller
{
    // Columns the list page shows (P1: nothing else is read)
    private const LIST_COLUMNS = [
        'id', 'item_name', 'quantity', 'unit', 'reason', 'expiry_date',
        'record_date', 'description', 'created_by', 'created_at',
    ];

    public function __construct(
        private WasteRecordService $records,
        private WasteSummaryService $summary,
    ) {
    }

    public function index(WasteRecordFilterRequest $request)
    {
        $filters = $request->validated();

        $records = WasteExpiryRecord::query()
            ->select(self::LIST_COLUMNS)
            ->when($filters['search'] ?? null, fn ($query, $search) => $query->where(
                'item_name',
                'like',
                '%' . addcslashes($search, '\\%_') . '%'
            ))
            ->when($filters['reason'] ?? null, fn ($query, $reason) => $query->where('reason', $reason))
            ->orderByDesc('record_date')
            ->orderByDesc('id')
            ->paginate($request->perPage())
            ->withQueryString();

        return view('waste-expiry.index', [
            'records' => $records,
            'summary' => $this->summary->counts(),
            'summaryCards' => $this->summary->cards(),
        ]);
    }

    public function create(Request $request)
    {
        Gate::authorize('create', WasteExpiryRecord::class);

        // Optional starting values, e.g. "Record waste" on the dashboard's
        // expiry watch. Invalid values are ignored.
        $prefill = validator($request->only(['item_name', 'unit', 'reason', 'expiry_date']), [
            'item_name' => ['string', 'max:255'],
            'unit' => [Rule::in(config('waste.units'))],
            'reason' => [Rule::enum(WasteReason::class)],
            'expiry_date' => ['date_format:Y-m-d'],
        ])->valid();

        // U2: start from the unit this user recorded last in this session
        $lastUnit = $request->session()->get('waste.last_unit');

        $unitSuggested = ! isset($prefill['unit'])
            && $request->query('unit') === null
            && in_array($lastUnit, config('waste.units'), true);

        if ($unitSuggested) {
            $prefill['unit'] = $lastUnit;
        }

        return view('waste-expiry.create', $this->formData() + [
            'wasteExpiryRecord' => new WasteExpiryRecord($prefill),
            'unitSuggested' => $unitSuggested,
        ]);
    }

    public function store(WasteExpiryRecordRequest $request)
    {
        $record = $this->attempt(
            $request,
            fn () => $this->records->create($request->validated(), $request->user())
        );

        $request->session()->put('waste.last_unit', $record->unit);

        return redirect()
            ->route('waste-expiry.index')
            ->with('success', 'Waste record created successfully.');
    }

    public function show(WasteExpiryRecord $wasteExpiryRecord)
    {
        Gate::authorize('view', $wasteExpiryRecord);

        $wasteExpiryRecord->load('creator:id,name');

        return view('waste-expiry.show', compact('wasteExpiryRecord'));
    }

    public function edit(WasteExpiryRecord $wasteExpiryRecord)
    {
        Gate::authorize('update', $wasteExpiryRecord);

        return view('waste-expiry.edit', $this->formData() + compact('wasteExpiryRecord'));
    }

    // The record is found by route-model binding before the request is
    // validated, so a missing record gives 404 even with invalid data
    public function update(WasteExpiryRecordRequest $request, WasteExpiryRecord $wasteExpiryRecord)
    {
        $this->attempt(
            $request,
            fn () => $this->records->update($wasteExpiryRecord, $request->validated(), $request->user()),
            $wasteExpiryRecord
        );

        return redirect()
            ->route('waste-expiry.index')
            ->with('success', 'Waste record updated successfully.');
    }

    public function destroy(Request $request, WasteExpiryRecord $wasteExpiryRecord)
    {
        Gate::authorize('delete', $wasteExpiryRecord);

        $this->attempt(
            $request,
            fn () => $this->records->delete($wasteExpiryRecord, $request->user()),
            $wasteExpiryRecord
        );

        // U1: the list offers "Undo" for this record
        return redirect()
            ->route('waste-expiry.index')
            ->with('success', 'Waste record deleted successfully.')
            ->with('undo', ['id' => $wasteExpiryRecord->id, 'label' => $wasteExpiryRecord->summaryLine()]);
    }

    // Undo a delete (the person who recorded it, for a few minutes) or
    // restore a deleted record (administrators)
    public function restore(Request $request, WasteExpiryRecord $wasteExpiryRecord)
    {
        // A repeated click finds nothing left to restore
        if (! $wasteExpiryRecord->trashed()) {
            Gate::authorize('view', $wasteExpiryRecord);

            return redirect()
                ->route('waste-expiry.index')
                ->with('success', 'This waste record was already restored. Nothing else was changed.');
        }

        Gate::authorize('restore', $wasteExpiryRecord);

        $this->attempt(
            $request,
            fn () => $this->records->restore($wasteExpiryRecord, $request->user()),
            $wasteExpiryRecord
        );

        return redirect()
            ->route('waste-expiry.index')
            ->with('success', "Restored the waste record “{$wasteExpiryRecord->summaryLine()}”.");
    }

    // Inventory item names for the item-name suggestions (U2)
    private function formData(): array
    {
        return [
            'inventoryItems' => InventoryItem::orderBy('item_name')->get(['item_name', 'unit']),
        ];
    }

    // R4 "exception detection and handling": a database fault during a
    // write has already been rolled back by the service's transaction (R2).
    // It is logged with its context, and the user returns to the form with
    // everything they typed and a clear message, ready to try again.
    private function attempt(Request $request, Closure $write, ?WasteExpiryRecord $record = null): mixed
    {
        try {
            return $write();
        } catch (QueryException $exception) {
            Log::error('Waste record write failed and was rolled back.', [
                'user_id' => $request->user()?->id,
                'route' => $request->route()?->getName(),
                'record_id' => $record?->id,
                'ip' => $request->ip(),
                'exception' => $exception,
            ]);

            throw new HttpResponseException(
                back()
                    ->withInput()
                    ->with('error', 'The waste record could not be saved, so nothing was changed. Please try again.')
            );
        }
    }
}
