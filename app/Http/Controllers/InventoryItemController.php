<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\InventoryItem;
use Illuminate\Support\Facades\DB;

class InventoryItemController extends Controller
{
    /**
     * Display inventory items with search and filters.
     */
    public function index(Request $request)
    {
        $search = trim((string) $request->input('search'));

        $category = in_array(
            $request->input('category'),
            InventoryItem::CATEGORIES,
            true
        ) ? $request->input('category') : null;

        $stock = array_key_exists(
            (string) $request->input('stock'),
            InventoryItem::STOCK_STATUSES
        ) ? $request->input('stock') : null;

        $inventoryItems = InventoryItem::query()
            ->when(
                $search !== '',
                fn ($query) => $query->where(
                    'item_name',
                    'like',
                    "%{$search}%"
                )
            )
            ->when(
                $category,
                fn ($query) => $query->where('category', $category)
            )
            ->stockStatus($stock)
            ->orderBy('item_name', 'asc')
            ->get();

        $summary = [
            'items' => InventoryItem::count(),
            'low' => InventoryItem::lowStock()->count(),
            'value' => (float) InventoryItem::sum(
                DB::raw('quantity * unit_price')
            ),
        ];

        return view('inventory.index', compact(
            'inventoryItems',
            'summary',
            'search',
            'category',
            'stock'
        ));
    }

    /**
     * Show the Add Inventory form.
     */
    public function create()
    {
        return view('inventory.create');
    }

    /**
     * Store a new inventory item.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'item_name' => 'required|string|max:255',
            'category' => 'required|in:' . implode(',', InventoryItem::CATEGORIES),
            'unit' => 'required|in:kg,g,litre,ml,pcs,pack,bottle,can,box,bag',
            'quantity' => 'required|numeric|min:0',
            'minimum_stock' => 'required|numeric|min:0',
            'unit_price' => 'required|numeric|min:0',
        ]);

        InventoryItem::create($validated);

        return redirect()
            ->route('inventory.index')
            ->with('success', 'Inventory item added successfully!');
    }

    /**
     * Display the selected inventory item.
     */
    public function show(string $id)
    {
        $inventoryItem = InventoryItem::findOrFail($id);

        return view('inventory.show', compact('inventoryItem'));
    }

    /**
     * Show the Edit Inventory form.
     */
    public function edit(string $id)
    {
        $inventoryItem = InventoryItem::findOrFail($id);

        return view('inventory.edit', compact('inventoryItem'));
    }

    /**
     * Update an existing inventory item.
     */
    public function update(Request $request, string $id)
    {
        $inventoryItem = InventoryItem::findOrFail($id);

        $validated = $request->validate([
            'item_name' => 'required|string|max:255',
            'category' => 'required|in:' . implode(',', InventoryItem::CATEGORIES),
            'unit' => 'required|in:kg,g,litre,ml,pcs,pack,bottle,can,box,bag',
            'quantity' => 'required|numeric|min:0',
            'minimum_stock' => 'required|numeric|min:0',
            'unit_price' => 'required|numeric|min:0',
        ]);

        $inventoryItem->update($validated);

        return redirect()
            ->route('inventory.index')
            ->with('success', 'Inventory item updated successfully!');
    }

    /**
     * Delete an inventory item.
     */
    public function destroy(string $id)
    {
        $inventoryItem = InventoryItem::findOrFail($id);

        $inventoryItem->delete();

        return redirect()
            ->route('inventory.index')
            ->with('success', 'Inventory item deleted successfully!');
    }
}
