<?php

namespace App\Services\Purchasing;

use App\Models\ActivityLog;
use App\Models\Purchase;
use App\Models\User;
use App\Services\AlertService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

// Records a supplier's answer to a purchase order. Fulfilment ("status")
// is never touched: approving an order does not mean it was delivered.
class SupplierApproval
{
    // What decide() did
    public const DECIDED = 'decided';          // the decision was recorded
    public const NOT_WAITING = 'not_waiting';  // the order no longer waits for this supplier
    public const CHANGED = 'changed';          // the order changed after the supplier's page was shown
    public const NO_VERSION = 'no_version';    // the page sent no valid version

    public function __construct(private AlertService $alerts, private PurchaseOrderLines $lines)
    {
    }

    /**
     * Approve or reject an order on behalf of the signed-in supplier.
     *
     * $version is the version of the order the supplier's page showed (see
     * PurchaseOrderLines::version). The order row is locked, then:
     *
     * - an order that no longer belongs to this supplier, or no longer waits
     *   for an answer, gets NOT_WAITING (a double click, two tabs, or an
     *   approve and a reject sent together record only one decision);
     * - a missing or malformed version gets NO_VERSION, and a version that
     *   is not the order as it is now gets CHANGED (C6): the supplier only
     *   ever answers the order they were shown;
     * - otherwise the decision is recorded: DECIDED.
     */
    public function decide(Purchase $purchase, User $supplier, string $decision, ?string $version, ?string $reason = null): string
    {
        if (! in_array($decision, ['approved', 'rejected'], true)) {
            throw new InvalidArgumentException("Unknown decision [{$decision}].");
        }

        $result = DB::transaction(function () use ($purchase, $supplier, $decision, $version, $reason) {
            // Staff edits lock the same row first (PurchaseController::update),
            // so an edit and a decision never overlap
            $current = Purchase::whereKey($purchase->getKey())
                ->forSupplier((int) $supplier->supplier_id)
                ->awaitingApproval()
                ->lockForUpdate()
                ->first();

            if ($current === null) {
                return self::NOT_WAITING;
            }

            if (! $this->lines->isVersion($version)) {
                return self::NO_VERSION;
            }

            $current->setRelation('items', $current->items()->lockForUpdate()->get());

            if (! hash_equals($this->lines->version($current), $version)) {
                return self::CHANGED;
            }

            $updated = Purchase::whereKey($purchase->getKey())
                ->forSupplier((int) $supplier->supplier_id)
                ->awaitingApproval()
                ->update([
                    'approval_status' => $decision,
                    'approval_responded_at' => now(),
                    'approval_responded_by' => $supplier->id,
                    'rejection_reason' => $decision === 'rejected' ? $reason : null,
                ]);

            if ($updated === 0) {
                return self::NOT_WAITING;
            }

            $purchase->refresh();

            // Kept in the activity log, so an earlier rejection is not lost
            // if staff later revise and resubmit the order
            ActivityLog::record(
                'purchase',
                $decision,
                $purchase,
                $decision === 'approved'
                    ? "Supplier {$purchase->supplier?->name} approved purchase order {$purchase->po_number} ({$purchase->itemNames()})"
                    : "Supplier {$purchase->supplier?->name} rejected purchase order {$purchase->po_number} ({$purchase->itemNames()}). Reason: {$reason}"
            );

            return self::DECIDED;
        });

        if ($result === self::DECIDED) {
            $this->alerts->purchaseDecided($purchase);
        }

        return $result;
    }
}
