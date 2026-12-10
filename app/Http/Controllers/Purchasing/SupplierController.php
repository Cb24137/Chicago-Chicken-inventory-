<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\SupplierRequest;
use App\Models\Purchase;
use App\Models\Supplier;
use Illuminate\Http\Request;

class SupplierController extends Controller
{
    // ========================================
    // DISPLAY ALL SUPPLIERS
    // ========================================
    public function index(Request $request)
    {
        $search = trim((string) $request->input('search'));

        $suppliers = Supplier::withCount('purchases')
            ->with('account:id,supplier_id,is_active')
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    foreach (['name', 'phone', 'email', 'products_supplied'] as $column) {
                        $query->orWhere($column, 'like', "%{$search}%");
                    }
                });
            })
            ->latest()
            ->paginate(10)
            ->withQueryString();

        // Summary cards: totals for all suppliers, whatever the search.
        // Order value is the value of orders placed (not cancelled), not money paid.
        $linkedOrders = fn () => Purchase::query()->has('supplier');

        $summary = [
            'suppliers' => Supplier::count(),
            'orders' => $linkedOrders()->count(),
            'withOrders' => $linkedOrders()->distinct()->count('supplier_id'),
            'orderValue' => (float) $linkedOrders()->where('status', '!=', 'cancelled')->sum('total_cost'),
            'unpriced' => $linkedOrders()->where('status', '!=', 'cancelled')->unpriced()->count(),
        ];

        return view('suppliers.index', compact('suppliers', 'search', 'summary'));
    }

    // ========================================
    // SHOW ADD SUPPLIER FORM
    // ========================================
    public function create()
    {
        return view('suppliers.create');
    }

    // ========================================
    // SAVE NEW SUPPLIER
    // ========================================
    public function store(SupplierRequest $request)
    {
        Supplier::create($request->validated());

        return redirect()
            ->route('suppliers.index')
            ->with('success', 'Supplier added successfully!');
    }

    // ========================================
    // VIEW SUPPLIER DETAILS
    // ========================================
    public function show(Supplier $supplier)
    {
        $supplier->load('account');

        $orders = $supplier->purchases()
            ->with('items')
            ->orderByDesc('purchase_date')
            ->orderByDesc('id')
            ->paginate(10);

        $summary = [
            'orders' => $supplier->purchases()->count(),
            'open' => $supplier->purchases()->open()->count(),
            'received' => $supplier->purchases()->where('status', 'received')->sum('total_cost'),
            'stats' => $supplier->approvalStats(),
        ];

        return view('suppliers.show', compact('supplier', 'orders', 'summary'));
    }

    // ========================================
    // SHOW EDIT SUPPLIER FORM
    // ========================================
    public function edit(Supplier $supplier)
    {
        return view('suppliers.edit', compact('supplier'));
    }

    // ========================================
    // UPDATE SUPPLIER
    // ========================================
    public function update(SupplierRequest $request, Supplier $supplier)
    {
        $supplier->update($request->validated());

        return redirect()
            ->route('suppliers.index')
            ->with('success', 'Supplier updated successfully!');
    }

    // ========================================
    // DELETE SUPPLIER
    // ========================================
    public function destroy(Supplier $supplier)
    {
        // Prevent deleting suppliers with purchase records
        if ($supplier->purchases()->exists()) {
            return redirect()
                ->route('suppliers.index')
                ->with('error', "Cannot delete {$supplier->name} because it has purchase orders.");
        }

        // A supplier portal account is linked to this record
        if ($supplier->account()->exists()) {
            return redirect()
                ->route('suppliers.index')
                ->with('error', "Cannot delete {$supplier->name} because it has a supplier portal account. Ask an administrator to remove the link first.");
        }

        $supplier->delete();

        return redirect()
            ->route('suppliers.index')
            ->with('success', 'Supplier deleted successfully!');
    }
}
