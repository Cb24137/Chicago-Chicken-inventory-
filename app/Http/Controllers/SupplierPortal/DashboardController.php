<?php

namespace App\Http\Controllers\SupplierPortal;

use App\Http\Controllers\Controller;
use App\Models\Purchase;
use App\Services\Purchasing\PurchaseOrderLines;
use Illuminate\Http\Request;

// Supplier portal home: order counts and the orders waiting for an answer.
// Every query is limited to the signed-in supplier's own orders.
class DashboardController extends Controller
{
    public function index(Request $request, PurchaseOrderLines $lines)
    {
        $user = $request->user();
        $supplier = $user->supplier;
        $orders = fn () => Purchase::with('items')->forSupplier($supplier->id);
        $pendingOrders = $orders()->awaitingApproval()->orderBy('purchase_date')->orderBy('id')->take(10)->get();

        return view('supplier-portal.dashboard', [
            'user' => $user,
            'supplier' => $supplier,
            'stats' => $supplier->approvalStats(),
            'pendingOrders' => $pendingOrders,
            // Sent with each listed order's Approve and Reject (C6)
            'orderVersions' => $pendingOrders
                ->mapWithKeys(fn (Purchase $order) => [$order->getKey() => $lines->version($order)])
                ->all(),
            'recentResponses' => $orders()->whereNotNull('approval_responded_at')
                ->orderByDesc('approval_responded_at')->take(5)->get(),
            'notifications' => $user->notifications()->take(5)->get(),
            'unreadCount' => $user->unreadNotifications()->count(),
        ]);
    }
}
