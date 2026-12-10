<?php

namespace App\Http\Controllers\WasteExpiry;

use App\Http\Controllers\Controller;
use App\Http\Requests\WasteExpiry\WasteExpiryRecordRequest;
use App\Models\WasteExpiryRecord;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

// Module 4: waste and expiry records
class WasteExpiryRecordController extends Controller
{
    public function index(Request $request)
    {
        $query = WasteExpiryRecord::query();

        if ($request->filled('search')) {
            $query->where(
                'item_name',
                'like',
                '%' . $request->input('search') . '%'
            );
        }

        if ($request->filled('reason')) {
            $query->where('reason', $request->input('reason'));
        }

        $records = $query->latest('record_date')
            ->paginate(10)
            ->withQueryString();

        $totalRecords = WasteExpiryRecord::count();

        $expiredCount = WasteExpiryRecord::whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<', now()->toDateString())
            ->count();

        $spoiledCount = WasteExpiryRecord::where('reason', 'spoiled')->count();
        $damagedCount = WasteExpiryRecord::where('reason', 'damaged')->count();

        return view('waste-expiry.index', compact(
            'records',
            'totalRecords',
            'expiredCount',
            'spoiledCount',
            'damagedCount'
        ));
    }

    public function create(Request $request)
    {
        // Optional starting values, e.g. "Record waste" on the dashboard's
        // expiry watch. Invalid values are ignored.
        $prefill = validator($request->only(['item_name', 'unit', 'reason', 'expiry_date']), [
            'item_name' => ['string', 'max:255'],
            'unit' => [Rule::in(['kg', 'g', 'litre', 'ml', 'pcs', 'pack', 'bottle', 'box'])],
            'reason' => [Rule::in(['expired', 'spoiled', 'damaged', 'other'])],
            'expiry_date' => ['date_format:Y-m-d'],
        ])->valid();

        return view('waste-expiry.create', [
            'wasteExpiryRecord' => new WasteExpiryRecord($prefill),
        ]);
    }

    public function store(WasteExpiryRecordRequest $request)
    {
        WasteExpiryRecord::create($request->validated());

        return redirect()
            ->route('waste-expiry.index')
            ->with('success', 'Waste record created successfully.');
    }

    public function show(WasteExpiryRecord $wasteExpiryRecord)
    {
        return view('waste-expiry.show', compact('wasteExpiryRecord'));
    }

    public function edit(WasteExpiryRecord $wasteExpiryRecord)
    {
        return view('waste-expiry.edit', compact('wasteExpiryRecord'));
    }

    // The record is found by route-model binding before the request is
    // validated, so a missing record gives 404 even with invalid data
    public function update(WasteExpiryRecordRequest $request, WasteExpiryRecord $wasteExpiryRecord)
    {
        $wasteExpiryRecord->update($request->validated());

        return redirect()
            ->route('waste-expiry.index')
            ->with('success', 'Waste record updated successfully.');
    }

    public function destroy(WasteExpiryRecord $wasteExpiryRecord)
    {
        $wasteExpiryRecord->delete();

        return redirect()
            ->route('waste-expiry.index')
            ->with('success', 'Waste record deleted successfully.');
    }
}
