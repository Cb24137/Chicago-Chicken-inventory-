<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Purchase;
use App\Models\Supplier;
use Illuminate\Http\Request;

// Admin monitor for supplier approvals: orders waiting for an answer and
// the history of supplier responses. Read-only: only suppliers decide.
class SupplierApprovalController extends Controller
{
    public function index(Request $request)
    {
        $search = trim((string) $request->input('search'));
        $approval = array_key_exists((string) $request->input('approval'), Purchase::APPROVAL_STATUSES)
            ? $request->input('approval')
            : null;
        $supplierId = $request->integer('supplier_id') ?: null;

        $orders = Purchase::with(['supplier.account', 'approvalResponder', 'items'])
            ->whereNotNull('approval_status')
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('po_number', 'like', "%{$search}%")
                        ->orWhereHas('items', fn ($items) => $items->where('item_name', 'like', "%{$search}%"))
                        ->orWhereHas('supplier', fn ($supplier) => $supplier->where('name', 'like', "%{$search}%"));
                });
            })
            ->when($approval === 'pending', fn ($query) => $query->awaitingApproval())
            ->when(in_array($approval, ['approved', 'rejected'], true), fn ($query) => $query->where('approval_status', $approval))
            ->when($supplierId, fn ($query) => $query->where('supplier_id', $supplierId))
            // Waiting orders oldest first, then the latest responses
            ->orderByRaw("CASE WHEN approval_status = 'pending' THEN 0 ELSE 1 END")
            ->orderByRaw("CASE WHEN approval_status = 'pending' THEN purchase_date END ASC")
            ->orderByDesc('approval_responded_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        $awaiting = Purchase::awaitingApproval();

        $summary = [
            'awaiting' => (clone $awaiting)->count(),
            'noAccount' => (clone $awaiting)->whereDoesntHave('supplier.account', fn ($account) => $account->where('is_active', true))->count(),
            'approved' => Purchase::where('approval_status', 'approved')->count(),
            'rejected' => Purchase::where('approval_status', 'rejected')->count(),
        ];

        return view('admin.supplier-approvals.index', [
            'orders' => $orders,
            'summary' => $summary,
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'approvalStatuses' => Purchase::APPROVAL_STATUSES,
            'filters' => compact('search', 'approval', 'supplierId'),
        ]);
    }
}
