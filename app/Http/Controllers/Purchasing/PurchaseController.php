<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\PurchaseOrderRequest;
use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Services\AlertService;
use App\Services\Purchasing\PurchaseOrderLines;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseController extends Controller
{
    public function __construct(private PurchaseOrderLines $lines)
    {
    }

    // Display all purchase orders with search, filters and pagination
    public function index(Request $request)
    {
        $search = trim((string) $request->input('search'));
        $status = in_array($request->input('status'), array_keys(Purchase::STATUSES), true)
            ? $request->input('status')
            : null;
        $approval = in_array($request->input('approval'), [...array_keys(Purchase::APPROVAL_STATUSES), 'none'], true)
            ? $request->input('approval')
            : null;
        $supplierId = $request->integer('supplier_id') ?: null;
        $from = $this->dateFilter($request->input('from'));
        $to = $this->dateFilter($request->input('to'));

        $purchases = Purchase::with(['supplier', 'items'])
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('po_number', 'like', "%{$search}%")
                        ->orWhereHas('items', fn ($items) => $items->where('item_name', 'like', "%{$search}%"))
                        ->orWhereHas('supplier', fn ($supplier) => $supplier->where('name', 'like', "%{$search}%"));
                });
            })
            ->when($status, fn ($query) => $query->where('status', $status))
            ->when($approval === 'pending', fn ($query) => $query->awaitingApproval())
            ->when($approval === 'none', fn ($query) => $query->whereNull('approval_status'))
            ->when(in_array($approval, ['approved', 'rejected'], true), fn ($query) => $query->where('approval_status', $approval))
            ->when($supplierId, fn ($query) => $query->where('supplier_id', $supplierId))
            ->when($from, fn ($query) => $query->whereDate('purchase_date', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('purchase_date', '<=', $to))
            ->orderByDesc('purchase_date')
            ->orderByDesc('id')
            ->paginate(10)
            ->withQueryString();

        // Totals are per order (the sum of its items), so nothing is counted twice
        $summary = [
            'total' => Purchase::count(),
            'open' => Purchase::whereIn('status', ['pending', 'ordered'])->count(),
            'received' => Purchase::where('status', 'received')->count(),
            'spending' => (float) Purchase::notCancelled()->sum('total_cost'),
            'unpriced' => Purchase::notCancelled()->unpriced()->count(),
        ];

        return view('purchases.index', [
            'purchases' => $purchases,
            'summary' => $summary,
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'statuses' => Purchase::STATUSES,
            'approvalStatuses' => Purchase::APPROVAL_STATUSES,
            'filters' => compact('search', 'status', 'approval', 'supplierId', 'from', 'to'),
        ]);
    }

    // Show create purchase order form
    public function create(Request $request)
    {
        $purchase = new Purchase([
            'supplier_id' => $request->integer('supplier_id') ?: null,
            'purchase_date' => today(),
        ]);

        // "Reorder" links from low-stock alerts pre-select the inventory item
        $item = InventoryItem::find($request->integer('inventory_item_id'));

        return view('purchases.create', $this->formData() + [
            'purchase' => $purchase,
            'rows' => [['id' => null, 'inventory_item_id' => $item?->id, 'quantity' => null]],
        ]);
    }

    // Save a new purchase order and its items. It starts as pending (not
    // yet ordered) and waits for the supplier's approval.
    public function store(PurchaseOrderRequest $request, AlertService $alerts)
    {
        $validated = $this->validatedOrder($request);

        $purchase = Purchase::createWithItems($validated['order'] + [
            'status' => 'pending',
            // Always today's date on the server, whatever the browser sends
            'purchase_date' => today()->toDateString(),
        ], $validated['lines']);

        $alerts->purchasePlaced($purchase);

        return redirect()
            ->route('purchases.index')
            ->with('success', "Purchase order {$purchase->po_number} created with "
                . $purchase->items->count() . ' ' . str('item')->plural($purchase->items->count())
                . ' (RM ' . number_format((float) $purchase->total_cost, 2) . ") and sent to {$purchase->supplier?->name} for approval.");
    }

    // Show one purchase order
    public function show(Purchase $purchase)
    {
        $purchase->load(['supplier.account', 'items.inventoryItem', 'approvalResponder']);

        return view('purchases.show', compact('purchase'));
    }

    // Show edit purchase order form
    public function edit(Purchase $purchase)
    {
        $purchase->load('items.inventoryItem');

        return view('purchases.edit', $this->formData() + [
            'purchase' => $purchase,
            'rows' => $purchase->items->map(fn ($line) => [
                'id' => $line->id,
                'inventory_item_id' => $line->inventory_item_id,
                'quantity' => (float) $line->quantity,
            ])->all(),
            // The version of the order this form shows (C5)
            'version' => $this->lines->version($purchase),
        ]);
    }

    // Update the supplier, items and notes. The purchase date never changes,
    // and delivery progress is changed with the order page's buttons instead.
    public function update(PurchaseOrderRequest $request, Purchase $purchase, AlertService $alerts)
    {
        // Loaded by the request for its rules (the same order instance)
        $purchase->loadMissing('items');

        // Once stock has been added, or the supplier has approved the order,
        // its items stay exactly as they are (an approved order also keeps
        // its supplier: see PurchaseOrderRequest)
        $itemsLocked = $request->itemsLocked();

        $validated = $this->validatedOrder($request, $purchase, $itemsLocked);
        $version = (string) $request->validated('version');
        $wasRejected = $purchase->isRejected();
        $before = $this->lines->signature($purchase->items);
        $itemsChanged = false;

        $refused = DB::transaction(function () use ($purchase, $validated, $version, $itemsLocked, $wasRejected, $before, &$itemsChanged) {
            // The form was checked against the order as it was when this
            // request started. Lock the order and stop if, since then, the
            // supplier answered, stock was added or a waiting order was
            // cancelled: saving now could change items that are locked or
            // undo the supplier's answer.
            $current = Purchase::whereKey($purchase->getKey())->lockForUpdate()->firstOrFail();

            if ($this->changedSinceChecked($purchase, $itemsLocked, $current)) {
                return 'stale';
            }

            // C5: the order as it is now, read under the lock (so any other
            // save has finished), must still be the version this form was
            // opened on. Otherwise saving would undo someone else's changes,
            // or write lines priced from an older copy of the order.
            $current->setRelation('items', $current->items()->lockForUpdate()->get());

            if (! hash_equals($this->lines->version($current), $version)) {
                return 'changed';
            }

            $purchase->fill($validated['order']);

            if (! $itemsLocked) {
                $this->lines->sync($purchase, $validated['lines']);
                $purchase->total_cost = $validated['total'];
                $itemsChanged = $before !== $this->lines->signature($purchase->items);
            }

            // Staff never approve or reject for the supplier: revising a
            // rejected order sends it back to them
            if ($wasRejected && ($itemsChanged || $purchase->isDirty(['supplier_id', 'notes']))) {
                $purchase->forceFill([
                    'approval_status' => 'pending',
                    'approval_responded_at' => null,
                    'approval_responded_by' => null,
                    'rejection_reason' => null,
                ]);
            }

            $purchase->save();

            return null;
        });

        // Nothing was saved, and nobody was notified
        if ($refused === 'stale') {
            return redirect()
                ->route('purchases.show', $purchase)
                ->with('error', "Purchase order {$purchase->po_number} was changed by someone else while you were editing it, so your changes were not saved. "
                    . 'Please check the order as it is now and edit it again if needed.');
        }

        // The edit form again, with the order as it is now and its new version
        if ($refused === 'changed') {
            return redirect()
                ->route('purchases.edit', $purchase)
                ->with('error', $request->changedByOthersMessage());
        }

        if ($wasRejected && ! $purchase->isRejected()) {
            return redirect()
                ->route('purchases.show', $purchase)
                ->with('success', "Purchase order {$purchase->po_number} updated and sent back to {$purchase->supplier?->name} for approval.");
        }

        // A waiting order's items changed: the same supplier sees the new version
        if ($itemsChanged && $purchase->isAwaitingApproval() && ! $purchase->wasChanged('supplier_id')) {
            $alerts->purchaseAwaitingSupplier($purchase, 'updated');
        }

        return redirect()
            ->route('purchases.show', $purchase)
            ->with('success', "Purchase order {$purchase->po_number} updated.");
    }

    // Whether the order changed, after this request read it, in a way that
    // matters to the update: the supplier's answer (or a resubmission), stock
    // added to an order whose items were still editable, or a waiting order
    // that was cancelled. Other changes, such as an approved order being
    // ordered or received, do not affect what the update may change.
    private function changedSinceChecked(Purchase $checked, bool $itemsLocked, Purchase $current): bool
    {
        return $current->approval_status !== $checked->approval_status
            || (! $itemsLocked && $current->hasAddedStock())
            || $current->isAwaitingApproval() !== $checked->isAwaitingApproval();
    }

    // Delete purchase order (its items are deleted with it)
    public function destroy(Purchase $purchase)
    {
        // Checked on the locked row, so an order received after this request
        // started is never deleted
        $blocked = DB::transaction(function () use ($purchase) {
            $locked = Purchase::whereKey($purchase->getKey())->lockForUpdate()->firstOrFail();

            // Orders that already added stock are part of the inventory history
            if ($locked->hasAddedStock()) {
                return true;
            }

            $locked->delete();

            return false;
        });

        $number = $purchase->po_number;

        if ($blocked) {
            return back()->with('error', "{$number} has already added stock to inventory, so it is kept as a stock record and cannot be deleted.");
        }

        return redirect()
            ->route('purchases.index')
            ->with('success', "Purchase order {$number} deleted successfully!");
    }

    /**
     * The order fields and the priced item lines, ready to save.
     *
     * PurchaseOrderRequest has already validated the supplier, notes and item
     * fields. The rows are then checked against the inventory and priced on
     * the server (PurchaseOrderLines); any problem there is reported as a
     * validation error, before anything is saved.
     *
     * Returns ['order' => [...], 'lines' => [...], 'total' => '123.45'|null]
     */
    private function validatedOrder(PurchaseOrderRequest $request, ?Purchase $purchase = null, bool $itemsLocked = false): array
    {
        $data = $request->validated();

        $order = Arr::only($data, ['supplier_id', 'notes']) + ['notes' => null];

        if ($itemsLocked) {
            return ['order' => $order, 'lines' => [], 'total' => $purchase?->total_cost];
        }

        $priced = $this->lines->price($data['items'], $purchase);

        if ($priced['errors'] !== []) {
            throw ValidationException::withMessages($priced['errors']);
        }

        return ['order' => $order, 'lines' => $priced['lines'], 'total' => $priced['total']];
    }

    private function formData(): array
    {
        $items = InventoryItem::orderBy('item_name')->get(['id', 'item_name', 'unit', 'unit_price', 'quantity']);

        return [
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'inventoryItems' => $items,
            // What the form shows for each item: its unit and saved price
            'itemCatalogue' => $items->mapWithKeys(fn (InventoryItem $item) => [$item->id => [
                'name' => $item->item_name,
                'unit' => Purchase::unitShort(Purchase::ORDER_UNIT_FOR_STOCK_UNIT[$item->unit] ?? $item->unit),
                'price' => (float) $item->unit_price,
                'whole' => $item->unit === 'pcs',
                'stock' => (float) $item->quantity,
            ]]),
            'maxItems' => PurchaseOrderRequest::MAX_ITEMS,
        ];
    }

    // Accept only real YYYY-MM-DD dates from the filter form
    private function dateFilter(?string $value): ?string
    {
        if (! $value || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value)->toDateString();
        } catch (\Throwable) {
            return null;
        }

        // Reject impossible dates such as 2026-02-31
        return $date === $value ? $date : null;
    }
}
