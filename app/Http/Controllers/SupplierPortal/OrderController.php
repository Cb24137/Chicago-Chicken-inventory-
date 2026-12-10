<?php

namespace App\Http\Controllers\SupplierPortal;

use App\Http\Controllers\Controller;
use App\Models\Purchase;
use App\Services\Purchasing\PurchaseOrderLines;
use App\Services\Purchasing\SupplierApproval;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

// Purchase orders placed with the signed-in supplier. Suppliers can read
// their orders and approve or reject them; they can never change prices,
// quantities, products or which supplier an order belongs to.
class OrderController extends Controller
{
    // Orders waiting for the supplier's answer, oldest first
    public function pending(Request $request, PurchaseOrderLines $lines)
    {
        $supplierId = (int) $request->user()->supplier_id;

        $orders = Purchase::with('items')->forSupplier($supplierId)
            ->awaitingApproval()
            ->orderBy('purchase_date')
            ->orderBy('id')
            ->paginate(10);

        return view('supplier-portal.orders.pending', [
            'orders' => $orders,
            // Sent with each listed order's Approve and Reject (C6)
            'orderVersions' => $orders->getCollection()
                ->mapWithKeys(fn (Purchase $order) => [$order->getKey() => $lines->version($order)])
                ->all(),
        ]);
    }

    // Every order placed with the supplier, with search and filters
    public function history(Request $request)
    {
        $supplierId = (int) $request->user()->supplier_id;
        $search = trim((string) $request->input('search'));
        $approval = in_array($request->input('approval'), [...array_keys(Purchase::APPROVAL_STATUSES), 'none'], true)
            ? $request->input('approval')
            : null;
        $from = $this->dateFilter($request->input('from'));
        $to = $this->dateFilter($request->input('to'));

        $orders = Purchase::with('items')->forSupplier($supplierId)
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('po_number', 'like', "%{$search}%")
                        ->orWhereHas('items', fn ($items) => $items->where('item_name', 'like', "%{$search}%"));
                });
            })
            ->when($approval === 'pending', fn ($query) => $query->awaitingApproval())
            ->when($approval === 'none', fn ($query) => $query->whereNull('approval_status'))
            ->when(in_array($approval, ['approved', 'rejected'], true), fn ($query) => $query->where('approval_status', $approval))
            ->when($from, fn ($query) => $query->whereDate('purchase_date', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('purchase_date', '<=', $to))
            ->orderByDesc('purchase_date')
            ->orderByDesc('id')
            ->paginate(10)
            ->withQueryString();

        return view('supplier-portal.orders.history', [
            'orders' => $orders,
            'approvalStatuses' => Purchase::APPROVAL_STATUSES,
            'filters' => compact('search', 'approval', 'from', 'to'),
        ]);
    }

    public function show(Purchase $purchase, PurchaseOrderLines $lines)
    {
        Gate::authorize('viewAsSupplier', $purchase);

        return view('supplier-portal.orders.show', [
            'order' => $purchase->load('items'),
            // Sent with Approve and Reject: the supplier answers this version (C6)
            'version' => $lines->version($purchase),
        ]);
    }

    public function approve(Request $request, Purchase $purchase, SupplierApproval $approval)
    {
        Gate::authorize('viewAsSupplier', $purchase);

        $result = $approval->decide($purchase, $request->user(), 'approved', $this->version($request));

        if ($result !== SupplierApproval::DECIDED) {
            return $this->notDecided($purchase, $result, 'approval');
        }

        return back()->with('success', "Purchase Order {$purchase->po_number} approved. Chicago Chicken City has been notified.");
    }

    public function reject(Request $request, Purchase $purchase, SupplierApproval $approval)
    {
        Gate::authorize('viewAsSupplier', $purchase);

        $validator = Validator::make($request->all(), [
            'rejection_reason' => ['required', 'string', 'min:5', 'max:1000'],
        ], [
            'rejection_reason.required' => 'Please give a reason for rejecting this order.',
            'rejection_reason.min' => 'Please describe the reason in at least 5 characters.',
        ], [
            'rejection_reason' => 'rejection reason',
        ]);

        // Errors are shown on the order page, which has the full rejection form
        if ($validator->fails()) {
            return redirect()
                ->to(route('supplier.orders.show', $purchase) . '#respond')
                ->withErrors($validator)
                ->withInput();
        }

        $reason = trim($validator->validated()['rejection_reason']);

        $result = $approval->decide($purchase, $request->user(), 'rejected', $this->version($request), $reason);

        if ($result !== SupplierApproval::DECIDED) {
            return $this->notDecided($purchase, $result, 'rejection');
        }

        return back()->with('success', "Purchase Order {$purchase->po_number} rejected. Chicago Chicken City has been notified of your reason.");
    }

    // The version of the order the supplier's page showed (C6), if sent as text
    private function version(Request $request): ?string
    {
        $version = $request->input('version');

        return is_string($version) ? $version : null;
    }

    // Why a decision was not recorded. A page that showed another version of
    // the order, or none, sends the supplier to the order as it is now.
    private function notDecided(Purchase $purchase, string $result, string $decision)
    {
        return match ($result) {
            SupplierApproval::CHANGED => redirect()->route('supplier.orders.show', $purchase)->with('error',
                "Chicago Chicken City changed {$purchase->po_number} after you opened it, so your {$decision} was not sent. "
                . 'Please review the updated order before approving or rejecting it.'),
            SupplierApproval::NO_VERSION => redirect()->route('supplier.orders.show', $purchase)->with('error',
                "Your response to {$purchase->po_number} was not sent because the page you used was out of date or incomplete. "
                . 'Please review the order and respond again.'),
            default => $this->noLongerWaiting($purchase),
        };
    }

    private function noLongerWaiting(Purchase $purchase)
    {
        $purchase->refresh();

        return back()->with('error', match (true) {
            $purchase->status === 'cancelled' => "{$purchase->po_number} was cancelled by Chicago Chicken City, so no response is needed.",
            $purchase->isApproved(), $purchase->isRejected() => "{$purchase->po_number} has already been {$purchase->approval_status}. A decision cannot be changed.",
            default => "{$purchase->po_number} does not need a response.",
        });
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

        return $date === $value ? $date : null;
    }
}
