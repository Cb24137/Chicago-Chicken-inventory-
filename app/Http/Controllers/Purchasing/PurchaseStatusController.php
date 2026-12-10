<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\Purchase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Delivery progress of a purchase order: marked as ordered, cancelled,
// received (adds stock once), and the received delivery's expiry date.
// Creating, editing and deleting orders stays in PurchaseController.
class PurchaseStatusController extends Controller
{
    // The order has been placed with the supplier. Only an order the supplier
    // has approved can be placed (orders from before supplier approval too).
    public function markOrdered(Purchase $purchase)
    {
        // Checked again on the locked row, so a request based on an older
        // page can never mark an order that is no longer allowed
        $blocked = DB::transaction(function () use ($purchase) {
            $locked = Purchase::whereKey($purchase->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->canBeMarkedOrdered()) {
                return $this->cannotMarkOrderedMessage($locked);
            }

            $locked->update(['status' => 'ordered']);

            return null;
        });

        if ($blocked !== null) {
            return back()->with('error', $blocked);
        }

        return back()->with('success', "Purchase order {$purchase->po_number} marked as ordered.");
    }

    public function cancel(Purchase $purchase)
    {
        // Checked again on the locked row, so a receive that finished after
        // this request started is never overwritten (a received order keeps
        // its stock and stays received)
        [$type, $message] = DB::transaction(function () use ($purchase) {
            $locked = Purchase::whereKey($purchase->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->canBeCancelled()) {
                return ['error', "{$locked->po_number} is already {$locked->statusLabel()}, so it cannot be cancelled."];
            }

            $wasAwaiting = $locked->isAwaitingApproval();
            $locked->update(['status' => 'cancelled']);

            return ['success', "Purchase order {$locked->po_number} cancelled."
                . ($wasAwaiting ? ' The supplier has been told no response is needed.' : '')];
        });

        return back()->with($type, $message);
    }

    // Confirm that the goods arrived - adds every linked item to inventory
    // stock, once. Staff can enter the delivery's expiry date for alerts.
    public function receive(Request $request, Purchase $purchase)
    {
        if (! $purchase->canBeReceived()) {
            return back()->with('error', $this->cannotReceiveMessage($purchase));
        }

        $data = $request->validate([
            'expiry_date' => ['nullable', 'date_format:Y-m-d'],
        ], [], ['expiry_date' => 'expiry date']);

        $purchase->load('items.inventoryItem');

        // Never combine units that cannot be converted
        $incompatible = $purchase->incompatibleItems();

        if ($incompatible->isNotEmpty()) {
            $line = $incompatible->first();

            return back()->with('error', "{$purchase->po_number} has “{$line->item_name}” ordered in {$line->unit}, but it is stocked in {$line->inventoryItem->unit}. Edit the order before receiving it.");
        }

        $added = [];

        // The approval and status are checked again on the locked row: two
        // receive requests, or a request from an older page, can never
        // receive an order that is no longer allowed. Stock is added once
        // (addReceivedStock also claims the order before adding stock).
        $blocked = DB::transaction(function () use ($purchase, $data, &$added) {
            $locked = Purchase::whereKey($purchase->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->canBeReceived()) {
                return $this->cannotReceiveMessage($locked);
            }

            $locked->update([
                'status' => 'received',
                'expiry_date' => $data['expiry_date'] ?? $locked->expiry_date,
            ]);
            $added = $locked->addReceivedStock();

            return null;
        });

        if ($blocked !== null) {
            return back()->with('error', $blocked);
        }

        return back()->with('success', $this->receivedMessage($purchase, $added));
    }

    // Why an order cannot be marked as ordered
    private function cannotMarkOrderedMessage(Purchase $purchase): string
    {
        return match (true) {
            $purchase->isRejected() => "{$purchase->po_number} was rejected by the supplier. Revise and resubmit it, or cancel it.",
            $purchase->status !== 'pending' => "{$purchase->po_number} is already {$purchase->statusLabel()}.",
            default => "{$purchase->po_number} is waiting for {$this->supplierName($purchase)} to approve it. It can be marked as ordered once the supplier approves it.",
        };
    }

    // Why an order cannot be received
    private function cannotReceiveMessage(Purchase $purchase): string
    {
        return match (true) {
            $purchase->status === 'received' => "{$purchase->po_number} has already been received.",
            $purchase->isRejected() => "{$purchase->po_number} was rejected by the supplier. Revise and resubmit it, or cancel it, instead of receiving it.",
            $purchase->status === 'cancelled' => "{$purchase->po_number} is cancelled, so it cannot be received.",
            default => "{$purchase->po_number} is waiting for {$this->supplierName($purchase)} to approve it. It can be received once the supplier approves it.",
        };
    }

    private function supplierName(Purchase $purchase): string
    {
        return $purchase->supplier?->name ?? 'the supplier';
    }

    // Correct the expiry date of a received delivery (re-arms its expiry alert)
    public function updateExpiry(Request $request, Purchase $purchase)
    {
        if ($purchase->status !== 'received') {
            return back()->with('error', "{$purchase->po_number} has not been received yet. Enter the expiry date when you receive it.");
        }

        $data = $request->validate([
            'expiry_date' => ['nullable', 'date_format:Y-m-d'],
        ], [], ['expiry_date' => 'expiry date']);

        $purchase->update(['expiry_date' => $data['expiry_date'] ?? null]);

        return back()->with('success', "Expiry date for {$purchase->po_number} updated.");
    }

    private function receivedMessage(Purchase $purchase, array $added): string
    {
        $message = "Purchase order {$purchase->po_number} marked as received.";

        if ($added !== []) {
            $message .= ' Stock added: ' . collect($added)
                ->map(fn ($line) => rtrim(rtrim(number_format($line['quantity'], 2, '.', ''), '0'), '.') . " {$line['unit']} {$line['name']}")
                ->implode(', ') . '.';
        } else {
            $message .= ' None of its items are linked to inventory, so stock levels were not changed.';
        }

        return $message;
    }
}
