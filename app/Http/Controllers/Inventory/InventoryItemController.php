<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\InventoryItemRequest;
use App\Models\InventoryItem;
use App\Models\StorageAssignment;
use App\Models\StorageLocation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Module 1: Food & Beverage Inventory
//
// The routes use the URL parameter {id} (/inventory/{id}), so the bound
// item arrives as "InventoryItem $id". Laravel's route model binding loads
// it before the controller runs: a missing item gives "404 not found" before
// any submitted data is validated.
class InventoryItemController extends Controller
{
    // Inventory list with optional search and filters
    public function index(Request $request)
    {
        $search = trim((string) $request->input('search'));
        $category = in_array($request->input('category'), InventoryItem::CATEGORIES, true) ? $request->input('category') : null;
        $stock = array_key_exists((string) $request->input('stock'), InventoryItem::STOCK_STATUSES) ? $request->input('stock') : null;

        $inventoryItems = InventoryItem::query()
            ->when($search !== '', fn ($query) => $query->where('item_name', 'like', "%{$search}%"))
            ->when($category, fn ($query) => $query->where('category', $category))
            ->stockStatus($stock)
            ->orderBy('item_name', 'asc')
            ->get();

        // Totals for all items, whatever the filters
        $summary = [
            'items' => InventoryItem::count(),
            'low' => InventoryItem::lowStock()->count(),
            'value' => (float) InventoryItem::sum(DB::raw('quantity * unit_price')),
        ];

        return view('inventory.index', compact('inventoryItems', 'summary', 'search', 'category', 'stock'));
    }

    // Add inventory item form
    public function create()
    {
        return view('inventory.create');
    }

    // Save a new inventory item
    public function store(InventoryItemRequest $request)
    {
        InventoryItem::create($request->validated());

        return redirect()
            ->route('inventory.index')
            ->with('success', 'Inventory item added successfully!');
    }

    // Item details
    public function show(InventoryItem $id)
    {
        $inventoryItem = $id;

        // The latest purchase order lines for this item
        $recentOrders = $inventoryItem->purchaseItems()
            ->with('purchase.supplier')
            ->latest('id')
            ->take(5)
            ->get();

        // Where the stock is kept (Module 3), by location name
        $storage = $inventoryItem->storageAssignments()
            ->with('storageLocation')
            ->orderBy(StorageLocation::select('name')->whereColumn('storage_locations.id', 'storage_assignments.storage_location_id'))
            ->get();

        return view('inventory.show', compact('inventoryItem', 'recentOrders', 'storage'));
    }

    // Edit inventory item form
    public function edit(InventoryItem $id)
    {
        return view('inventory.edit', ['inventoryItem' => $id]);
    }

    // Save changes to an inventory item
    public function update(InventoryItemRequest $request, InventoryItem $id)
    {
        $typed = $request->safe()->only(InventoryItemRequest::FIELDS);
        $opened = $request->validated('original');

        $changedByOthers = DB::transaction(function () use ($id, $typed, $opened) {
            $item = InventoryItem::whereKey($id->id)->lockForUpdate()->firstOrFail();

            // The form may have been opened before the item changed (for
            // example stock was received). Compared field by field with the
            // values the form was opened with: a field not changed on the
            // form keeps its current value, a field changed on the form is
            // saved, and if someone else changed that same field in the
            // meantime nothing is saved.
            $changes = [];
            $conflicts = [];

            foreach (InventoryItemRequest::FIELDS as $field) {
                if ($this->sameValue($field, $typed[$field], $opened[$field])) {
                    continue;
                }

                if ($this->sameValue($field, $item->getAttribute($field), $opened[$field])) {
                    $changes[$field] = $typed[$field];
                } else {
                    $conflicts[] = $field;
                }
            }

            if ($conflicts !== []) {
                return $this->changedByOthersMessage($item, $opened, $conflicts);
            }

            // Keep Module 3 storage assignments consistent with the stock that
            // will be saved. The row is locked so no assignment can be added
            // between the check and the update.
            $unit = $changes['unit'] ?? $item->unit;
            $quantity = $changes['quantity'] ?? $item->quantity;
            $assigned = (float) $item->storageAssignments()->sum('quantity');

            if ($assigned > 0) {
                $assignedLabel = StorageAssignment::formatQuantity($assigned, $item->unit);

                if ($unit !== $item->unit) {
                    throw ValidationException::withMessages([
                        'unit' => "The unit cannot be changed while {$assignedLabel} of this item is assigned to storage locations. Remove it from storage first.",
                    ]);
                }

                if (round((float) $quantity * 100) < round($assigned * 100)) {
                    throw ValidationException::withMessages([
                        'quantity' => "{$assignedLabel} of this item is assigned to storage locations, so the stock cannot be lower than that. "
                            . "Reduce those assignments under Storage Locations first, or enter at least {$assignedLabel}.",
                    ]);
                }
            }

            $item->update($changes);

            return null;
        });

        // Nothing was saved: show the form again with the current values
        if ($changedByOthers !== null) {
            return redirect()
                ->route('inventory.edit', $id)
                ->with('error', $changedByOthers);
        }

        return redirect()
            ->route('inventory.index')
            ->with('success', 'Inventory item updated successfully!');
    }

    // Whether two values of a form field are the same. Amounts are compared
    // to 2 decimal places, as they are stored.
    private function sameValue(string $field, mixed $first, mixed $second): bool
    {
        if (in_array($field, ['quantity', 'minimum_stock', 'unit_price'], true)) {
            return round((float) $first, 2) === round((float) $second, 2);
        }

        return trim((string) $first) === trim((string) $second);
    }

    // Which fields someone else changed after the form was opened, with
    // their value now and when the form was opened
    private function changedByOthersMessage(InventoryItem $item, array $opened, array $fields): string
    {
        $labels = [
            'item_name' => 'name', 'category' => 'category', 'unit' => 'unit',
            'quantity' => 'stock quantity', 'minimum_stock' => 'minimum stock', 'unit_price' => 'unit price',
        ];

        $describe = fn (string $field, mixed $value, ?string $unit) => match ($field) {
            'quantity', 'minimum_stock' => StorageAssignment::formatQuantity($value, $unit),
            'unit_price' => 'RM ' . number_format((float) $value, 2),
            'item_name' => "“{$value}”",
            default => (string) $value,
        };

        $details = array_map(fn (string $field) => sprintf(
            'The %s is now %s (it was %s when you opened the form).',
            $labels[$field],
            $describe($field, $item->getAttribute($field), $item->unit),
            $describe($field, $opened[$field], $opened['unit']),
        ), $fields);

        return "“{$item->item_name}” was changed by someone else while you were editing it, so your changes were not saved. "
            . implode(' ', $details) . ' ' . InventoryItemRequest::RELOAD;
    }

    // Delete an inventory item
    public function destroy(InventoryItem $id)
    {
        $inventoryItem = $id;

        // Stock kept in storage locations must be removed from them first (Module 3)
        if ($inventoryItem->storageAssignments()->exists()) {
            return back()->with('error', "“{$inventoryItem->item_name}” is still assigned to storage locations ("
                . StorageAssignment::formatQuantity($inventoryItem->assignedQuantity(), $inventoryItem->unit)
                . '). Remove it from storage before deleting the item.');
        }

        $inventoryItem->delete();

        return redirect()
            ->route('inventory.index')
            ->with('success', 'Inventory item deleted successfully!');
    }
}
