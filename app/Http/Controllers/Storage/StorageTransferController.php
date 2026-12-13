<?php

namespace App\Http\Controllers\Storage;

use App\Http\Controllers\Controller;
use App\Http\Requests\Storage\TransferInventoryRequest;
use App\Models\InventoryItem;
use App\Models\StorageAssignment;
use App\Models\StorageLocation;
use App\Models\StorageMovement;
use App\Services\Storage\StorageAllocation;
use App\Support\SearchTerm;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

// Module 3: move stock between storage locations (total stock never changes)
class StorageTransferController extends Controller
{
    public function __construct(private StorageAllocation $allocation)
    {
    }

    // Transfer history, newest first
    public function index(Request $request)
    {
        $search = SearchTerm::from($request->query('search'));
        $locationId = $request->integer('location') ?: null;

        $transfers = StorageMovement::query()
            ->where('type', 'transferred')
            ->with('user:id,name')
            ->when($search !== '', fn ($query) => $query->where('item_name', 'like', SearchTerm::contains($search)))
            ->when($locationId, fn ($query) => $query->forLocation($locationId))
            ->latest('id')
            ->paginate(config('storage.history_per_page', 15))
            ->withQueryString();

        return view('storage.transfers.index', [
            'transfers' => $transfers,
            'search' => $search,
            'locationId' => $locationId,
            'locations' => StorageLocation::orderBy('name')->get(['id', 'name']),
        ]);
    }

    // Transfer Inventory form (can be opened pre-filled from a location or item)
    public function create(Request $request)
    {
        $assignments = StorageAssignment::query()
            ->with(['inventoryItem:id,item_name,unit,quantity', 'storageLocation:id,name,is_active'])
            ->get();

        // Only items that are stored somewhere can be transferred
        $items = $assignments->pluck('inventoryItem')->unique('id')->sortBy('item_name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        // { itemId: [{ id, name, quantity }] } for the "From" list
        $sources = $assignments->groupBy('inventory_item_id')->map(fn ($rows) => $rows
            ->sortBy('storageLocation.name', SORT_NATURAL | SORT_FLAG_CASE)
            ->map(fn (StorageAssignment $row) => [
                'id' => $row->storage_location_id,
                'name' => $row->storageLocation->name . ($row->storageLocation->is_active ? '' : ' (inactive)'),
                'quantity' => (float) $row->quantity,
            ])->values());

        return view('storage.transfers.create', [
            'items' => $items,
            'sources' => $sources,
            'sourceLocations' => $assignments->pluck('storageLocation')->unique('id')->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values(),
            'destinations' => StorageLocation::active()->orderBy('name')->get(['id', 'name', 'type']),
            'selectedItemId' => $request->integer('inventory_item_id') ?: null,
            'selectedFromId' => $request->integer('from_location_id') ?: null,
            'token' => (string) Str::uuid(),
        ]);
    }

    public function store(TransferInventoryRequest $request)
    {
        $item = InventoryItem::findOrFail($request->integer('inventory_item_id'));
        $from = StorageLocation::findOrFail($request->integer('from_location_id'));
        $to = StorageLocation::findOrFail($request->integer('to_location_id'));

        $movement = $this->allocation->transfer(
            $item,
            $from,
            $to,
            $request->input('quantity'),
            $request->input('reason'),
            $request->input('request_token'),
        );

        $message = $movement->wasRecentlyCreated
            ? $movement->summary() . '. Total stock of ' . $item->item_name . ' is unchanged at '
                . StorageAssignment::formatQuantity($item->fresh()->quantity, $item->unit) . '.'
            : 'This transfer was already submitted, so nothing was changed again.';

        return redirect()
            ->route('storage-locations.show', $from)
            ->with('success', $message);
    }
}
