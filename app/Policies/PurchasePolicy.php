<?php

namespace App\Policies;

use App\Models\Purchase;
use App\Models\User;
use Illuminate\Auth\Access\Response;

// Supplier portal access to purchase orders. Staff and administrators use
// the internal Purchase Orders module, which is protected by the role:admin,staff route group.
class PurchasePolicy
{
    // A supplier sees only orders placed with their own supplier record.
    // Other suppliers' orders are reported as "not found".
    public function viewAsSupplier(User $user, Purchase $purchase): Response
    {
        return $this->ownsOrder($user, $purchase)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    // Only the supplier can approve or reject, and only while it is waiting
    public function respond(User $user, Purchase $purchase): Response
    {
        if (! $this->ownsOrder($user, $purchase)) {
            return Response::denyAsNotFound();
        }

        return $purchase->isAwaitingApproval()
            ? Response::allow()
            : Response::deny("{$purchase->po_number} is no longer waiting for your response.");
    }

    private function ownsOrder(User $user, Purchase $purchase): bool
    {
        return $user->isSupplier()
            && $user->is_active
            && $user->supplier_id !== null
            && (int) $purchase->supplier_id === (int) $user->supplier_id;
    }
}
