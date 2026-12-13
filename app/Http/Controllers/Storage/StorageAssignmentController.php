<?php

namespace App\Http\Controllers\Storage;

use App\Http\Controllers\Controller;
use App\Http\Requests\Storage\AssignInventoryRequest;
use App\Http\Requests\Storage\CorrectAssignmentRequest;
use App\Models\InventoryItem;
use App\Models\StorageAssignment;
use App\Models\StorageLocation;
use App\Models\StorageMovement;
use App\Services\Storage\StorageAllocation;
use App\Services\Storage\StorageMonitor;
use App\Support\SearchTerm;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

// Module 3: which inventory items are kept in which storage locations
class StorageAssignmentController extends Controller
{
    public function __construct(
        private StorageAllocation $allocation,
        private StorageMonitor $monitor,
    ) {
    }

    // Assigned items (searchable) and items with stock not yet in storage
    public function index(Request $request)
    {
        $search = SearchTerm::from($request->query('search'));
        $category = in_array($request->query('category'), InventoryItem::CATEGORIES, true) ? $request->query('category') : null;
        $locationId = $request->integer('location') ?: null;

        $assignments = StorageAssignment::query()
            ->select('storage_assignments.*')
            ->join('inventory_items', 'inventory_items.id', '=', 'storage_assignments.inventory_item_id')
            ->join('storage_locations', 'storage_locations.id', '=', 'storage_assignments.storage_location_id')
            ->with(['inventoryItem', 'storageLocation'])
            ->when($search !== '', fn ($query) => $query->where('inventory_items.item_name', 'like', SearchTerm::contains($search)))
            ->when($category, fn ($query) => $query->where('inventory_items.category', $category))
            ->when($locationId, fn ($query) => $query->where('storage_assignments.storage_location_id', $locationId))
            ->orderBy('inventory_items.item_name')
            ->orderBy('storage_locations.name')
            ->paginate(config('storage.history_per_page', 15))
            ->withQueryString();

        $unassigned = InventoryItem::query()
            ->withAssignedQuantity()
            ->withUnassignedStock()
            ->when($search !== '', fn ($query) => $query->where('item_name', 'like', SearchTerm::contains($search)))
            ->when($category, fn ($query) => $query->where('category', $category))
            ->orderBy('item_name')
            ->paginate(config('storage.per_page', 10), ['*'], 'unassigned_page')
            ->withQueryString();

        return view('storage.assignments.index', [
            'assignments' => $assignments,
            'unassigned' => $unassigned,
            'search' => $search,
            'category' => $category,
            'locationId' => $locationId,
            'locations' => StorageLocation::orderBy('name')->get(['id', 'name', 'is_active']),
            'summary' => [
                'assignments' => StorageAssignment::count(),
                'items' => StorageAssignment::distinct()->count('inventory_item_id'),
                'unassigned' => InventoryItem::withUnassignedStock()->count(),
            ],
        ]);
    }

    // Assign Inventory form (can be opened pre-filled from other pages)
    public function create(Request $request)
    {
        $items = InventoryItem::withAssignedQuantity()->orderBy('item_name')->get();
        $locations = StorageLocation::active()->orderBy('name')->get();

        // Existing quantities per item and location, so the form can offer
        // "Add to the existing quantity" before it is submitted
        $existing = StorageAssignment::query()
            ->whereIn('storage_location_id', $locations->modelKeys())
            ->get(['inventory_item_id', 'storage_location_id', 'quantity'])
            ->mapWithKeys(fn ($row) => ["{$row->inventory_item_id}:{$row->storage_location_id}" => (float) $row->quantity]);

        return view('storage.assignments.create', [
            'items' => $items,
            'locations' => $locations,
            'existing' => $existing,
            'selectedItem' => $items->firstWhere('id', $request->integer('inventory_item_id')),
            'selectedLocationId' => $request->integer('storage_location_id') ?: null,
            'prefillQuantity' => is_numeric($request->input('quantity')) && $request->input('quantity') > 0 ? (float) $request->input('quantity') : null,
            'token' => (string) Str::uuid(),
        ]);
    }

    public function store(AssignInventoryRequest $request)
    {
        $item = InventoryItem::findOrFail($request->integer('inventory_item_id'));
        $location = StorageLocation::findOrFail($request->integer('storage_location_id'));

        $movement = $this->allocation->assign(
            $item,
            $location,
            $request->input('quantity'),
            $request->input('notes'),
            $request->boolean('add_to_existing'),
            $request->input('request_token'),
        );

        return redirect()
            ->route('storage-locations.show', $location)
            ->with('success', $this->resultMessage($movement, $item->fresh(), $location));
    }

    // Correct Quantity form for one item in one location
    public function edit(StorageAssignment $assignment)
    {
        $assignment->load(['inventoryItem', 'storageLocation']);
        $item = $assignment->inventoryItem;
        $elsewhere = round($item->assignedQuantity() - (float) $assignment->quantity, 2);

        return view('storage.assignments.edit', [
            'assignment' => $assignment,
            'item' => $item,
            'location' => $assignment->storageLocation,
            'elsewhere' => $elsewhere,
            // More can only be added to an active location
            'maximum' => $assignment->storageLocation->is_active
                ? round((float) $item->quantity - $elsewhere, 2)
                : (float) $assignment->quantity,
            'token' => (string) Str::uuid(),
        ]);
    }

    public function update(CorrectAssignmentRequest $request, StorageAssignment $assignment)
    {
        $location = $assignment->storageLocation;

        $movement = $this->allocation->correct(
            $assignment,
            $request->input('quantity'),
            $request->input('reason'),
            $request->input('request_token'),
        );

        return redirect()
            ->route('storage-locations.show', $location)
            ->with('success', $this->resultMessage($movement, $assignment->inventoryItem->fresh(), $location));
    }

    // Remove Assignment: the item leaves this location only. Its inventory
    // record and stock are kept (now unassigned); nothing is written off.
    public function destroy(StorageAssignment $assignment)
    {
        $assignment->load(['inventoryItem', 'storageLocation']);
        $item = $assignment->inventoryItem;
        $location = $assignment->storageLocation;

        $movement = $this->allocation->remove($assignment);
        $unassigned = StorageAssignment::formatQuantity($item->fresh()->unassignedQuantity(), $item->unit);

        return back()->with('success', "Removed {$item->item_name} ({$movement->quantityLabel()}) from {$location->name}. "
            . "The inventory item was not deleted or recorded as waste: {$unassigned} of {$item->item_name} is now unassigned stock.");
    }

    // e.g. "Assigned 20 kg of Frozen Chicken to Freezer A. 10 kg of Frozen Chicken is still unassigned."
    private function resultMessage(StorageMovement $movement, InventoryItem $item, StorageLocation $location): string
    {
        if (! $movement->wasRecentlyCreated) {
            return 'This form was already submitted, so nothing was changed again.';
        }

        $message = $movement->summary() . '.';
        $unassigned = $item->unassignedQuantity();

        $message .= $unassigned > 0
            ? ' ' . StorageAssignment::formatQuantity($unassigned, $item->unit) . " of {$item->item_name} is still unassigned."
            : " All {$item->item_name} stock is now assigned to storage locations.";

        $units = $this->monitor->unitTotals([$location->id])->get($location->id)['units'] ?? [];
        $usage = $this->monitor->capacity($location, $units);

        if ($usage->needsAttention()) {
            $message .= " Note: {$location->name} is now at {$usage->label()}.";
        }

        return $message;
    }
}
