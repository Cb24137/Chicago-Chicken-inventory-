<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\StorageTemperatureReading;
use App\Models\User;
use App\Models\WasteExpiryRecord;
use App\Notifications\InventoryAlert;
use App\Support\Quiet;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// Decides when an in-app notification is due and who receives it.
// The person who performed an action is never notified about it.
class AlertService
{
    // False while the daily check runs: it is not anyone's action, so the
    // person whose dashboard visit started it must still be notified
    private bool $excludeActor = true;

    // ---------- Stock levels ----------

    // Alerts once when an item becomes low or runs out, and re-arms the
    // alert after the item is restocked above its minimum.
    public function checkStock(InventoryItem $item): void
    {
        $severity = ['low' => 1, 'out' => 2];
        $level = $item->stockLevel();
        $alerted = $item->stock_alert_level;

        if ($level === $alerted) {
            return;
        }

        if ($level !== null && $severity[$level] > ($severity[$alerted] ?? 0)) {
            $this->send($this->everyone(), $level === 'out'
                ? new InventoryAlert(
                    'stock', 'critical', 'Out of stock',
                    "Critical: {$item->item_name} is out of stock.",
                    route('inventory.index', ['search' => $item->item_name], false)
                )
                : new InventoryAlert(
                    'stock', 'warning', 'Low stock',
                    "Warning: {$item->item_name} has reached its minimum stock level "
                    . "({$this->amount($item->quantity)} {$item->unit} left, minimum {$this->amount($item->minimum_stock)} {$item->unit}).",
                    route('inventory.index', ['search' => $item->item_name], false)
                ));
        }

        // Remember the current level (clears it once the item is restocked)
        DB::table('inventory_items')->where('id', $item->id)->update(['stock_alert_level' => $level]);
        $item->stock_alert_level = $level;
        $item->syncOriginalAttribute('stock_alert_level');
    }

    // ---------- Purchase orders ----------

    // A new order and its items are saved: tell the administrators, and ask
    // the supplier to approve or reject it. (Called once the items exist.)
    public function purchasePlaced(Purchase $purchase): void
    {
        if (Quiet::active()) {
            return;
        }

        $this->purchaseCreated($purchase);

        if ($purchase->isAwaitingApproval()) {
            $this->purchaseAwaitingSupplier($purchase, 'new');
        }
    }

    public function purchaseCreated(Purchase $purchase): void
    {
        $this->send($this->admins(), new InventoryAlert(
            'purchase', 'info', 'New purchase order',
            "New purchase order {$purchase->po_number} has been created: {$this->orderSummary($purchase)} (status: {$purchase->statusLabel()}).",
            route('purchases.show', $purchase, false)
        ));
    }

    public function purchaseStatusChanged(Purchase $purchase): void
    {
        $alert = match ($purchase->status) {
            'ordered' => [$this->admins(), 'info', 'Order placed', "Purchase order {$purchase->po_number} has been ordered from {$purchase->supplier?->name}."],
            'received' => [$this->everyone(), 'success', 'Order received', "Purchase order {$purchase->po_number} has been marked as received: {$this->orderSummary($purchase)}."],
            'cancelled' => [$this->admins(), 'warning', 'Order cancelled', "Purchase order {$purchase->po_number} has been cancelled."],
            default => null,
        };

        if ($alert) {
            [$users, $severity, $title, $message] = $alert;
            $this->send($users, new InventoryAlert('purchase', $severity, $title, $message, route('purchases.show', $purchase, false)));
        }
    }

    // ---------- Supplier approval ----------

    // Tells the supplier an order is waiting for their answer.
    // $reason: new (just placed with them), updated (still waiting, terms
    // changed) or resubmitted (revised after they rejected it).
    public function purchaseAwaitingSupplier(Purchase $purchase, string $reason = 'new'): void
    {
        [$title, $message] = match ($reason) {
            'resubmitted' => ['Purchase order revised', "Purchase Order {$purchase->po_number} was revised and is waiting for your response again."],
            'updated' => ['Purchase order updated', "Purchase Order {$purchase->po_number} was updated and is waiting for your response."],
            default => ['New purchase order', "New Purchase Order {$purchase->po_number} is waiting for your response."],
        };

        $this->send($this->supplierAccounts($purchase), new InventoryAlert(
            'purchase', 'info', $title,
            $message . " {$this->orderSummary($purchase, withSupplier: false)}.",
            route('supplier.orders.show', $purchase, false)
        ));
    }

    // A waiting order was cancelled, so the supplier no longer needs to answer
    public function purchaseWithdrawnFromSupplier(Purchase $purchase): void
    {
        $this->send($this->supplierAccounts($purchase), new InventoryAlert(
            'purchase', 'warning', 'Purchase order cancelled',
            "Purchase Order {$purchase->po_number} has been cancelled by Chicago Chicken City. No response is needed.",
            route('supplier.orders.show', $purchase, false)
        ));
    }

    // The supplier approved or rejected: tell staff and administrators
    public function purchaseDecided(Purchase $purchase): void
    {
        $alert = $purchase->isApproved()
            ? new InventoryAlert(
                'purchase', 'success', 'Order approved by supplier',
                "Purchase Order {$purchase->po_number} has been approved by the supplier ({$purchase->supplier?->name}).",
                route('purchases.show', $purchase, false)
            )
            : new InventoryAlert(
                'purchase', 'critical', 'Order rejected by supplier',
                "Purchase Order {$purchase->po_number} has been rejected by the supplier ({$purchase->supplier?->name}). Reason: {$purchase->rejection_reason}",
                route('purchases.show', $purchase, false)
            );

        $this->send($this->everyone(), $alert);
    }

    // ---------- Expiry ----------

    // Alerts once when a received delivery is within the expiry window
    public function checkExpiry(Purchase $purchase): void
    {
        $days = $purchase->daysUntilExpiry();

        if ($purchase->status !== 'received' || $days === null || $purchase->expiry_alert_sent_at
            || $days > config('inventory.expiry_alert_days') || $days < -7) {
            return;
        }

        $date = $purchase->expiry_date->format('d M Y');
        $when = match (true) {
            $days < 0 => "expired on {$date}",
            $days === 0 => 'expires today',
            $days === 1 => "expires tomorrow ({$date})",
            default => "expires in {$days} days ({$date})",
        };

        $this->send($this->everyone(), new InventoryAlert(
            'expiry', $days < 0 ? 'critical' : 'warning', $days < 0 ? 'Delivery expired' : 'Approaching expiry',
            "Warning: {$purchase->itemNames()} from {$purchase->po_number} {$when}.",
            route('purchases.show', $purchase, false)
        ));

        DB::table('purchases')->where('id', $purchase->id)->update(['expiry_alert_sent_at' => now()]);
        $purchase->expiry_alert_sent_at = now();
        $purchase->syncOriginalAttribute('expiry_alert_sent_at');
    }

    // ---------- Waste and staff ----------

    public function wasteRecorded(WasteExpiryRecord $record): void
    {
        $this->send($this->admins(), new InventoryAlert(
            'waste', 'warning', 'Waste recorded',
            "New waste record: {$this->amount($record->quantity)} {$record->unit} of {$record->item_name} ({$record->reason}).",
            route('waste-expiry.show', $record, false)
        ));
    }

    // ---------- Storage (Module 3) ----------

    // A manually recorded temperature is outside the location's limits
    public function temperatureOutOfRange(StorageTemperatureReading $reading): void
    {
        $location = $reading->storageLocation;

        $this->send($this->everyone(), new InventoryAlert(
            'storage', 'critical', 'Storage temperature warning',
            "{$location->name}: {$reading->temperatureLabel()} recorded at {$reading->recorded_at->format('g:i A, d M')} is "
            . strtolower($reading->statusLabel()) . " (safe range {$location->temperatureLimitsLabel()}).",
            route('storage-locations.show', $location, false)
        ));
    }

    public function staffAccountChanged(User $staff, string $action): void
    {
        $this->send($this->admins(), new InventoryAlert(
            'staff', 'info',
            $action === 'created' ? 'Staff account created' : 'Staff account removed',
            $action === 'created'
                ? "A staff account was created for {$staff->name} ({$staff->email})."
                : "The staff account for {$staff->name} ({$staff->email}) was deleted.",
            route('admin.staff.index', [], false)
        ));
    }

    // ---------- Daily check ----------

    // XAMPP does not run Laravel's scheduler, so this runs on the first
    // dashboard visit each day (and from "php artisan inventory:check-alerts").
    // Returns the number of notifications sent.
    public function runDailyChecks(bool $force = false): int
    {
        if (! $force && ! Cache::add('inventory-alerts-checked-' . today()->toDateString(), true, now()->endOfDay())) {
            return 0;
        }

        $before = DB::table('notifications')->count();
        $this->excludeActor = false;

        try {
            InventoryItem::query()->get()->each(fn (InventoryItem $item) => $this->checkStock($item));

            Purchase::expiryWatch()->whereNull('expiry_alert_sent_at')->get()
                ->each(fn (Purchase $purchase) => $this->checkExpiry($purchase));
        } finally {
            $this->excludeActor = true;
        }

        return DB::table('notifications')->count() - $before;
    }

    // ---------- Helpers ----------

    private function everyone(): Collection
    {
        return $this->recipients(adminsOnly: false);
    }

    private function admins(): Collection
    {
        return $this->recipients(adminsOnly: true);
    }

    // Internal alerts go to active administrators and staff, never to suppliers
    private function recipients(bool $adminsOnly): Collection
    {
        return User::internal()
            ->when($adminsOnly, fn ($query) => $query->where('role', 'admin'))
            ->when($this->excludeActor ? auth()->id() : null, fn ($query, $actorId) => $query->whereKeyNot($actorId))
            ->get();
    }

    // Active login accounts of the order's supplier
    private function supplierAccounts(Purchase $purchase): Collection
    {
        return User::query()
            ->where('role', 'supplier')
            ->where('is_active', true)
            ->where('supplier_id', $purchase->supplier_id)
            ->get();
    }

    private function send(Collection $users, InventoryAlert $alert): void
    {
        if (! Quiet::active() && $users->isNotEmpty()) {
            Notification::send($users, $alert);
        }
    }

    // e.g. "Chicken Breast 2 kg, Tomatoes 3 kg, total RM 47.00 from Fresh Farm"
    private function orderSummary(Purchase $purchase, bool $withSupplier = true): string
    {
        $items = $purchase->items;
        $listed = $items->take(3)
            ->map(fn ($line) => "{$line->item_name} {$this->amount($line->quantity)} " . Purchase::unitShort($line->unit))
            ->implode(', ');

        if ($items->count() > 3) {
            $listed .= ' and ' . ($items->count() - 3) . ' more ' . ($items->count() - 3 === 1 ? 'item' : 'items');
        }

        return $listed
            . ($purchase->isPriced() ? ', total RM ' . number_format((float) $purchase->total_cost, 2) : '')
            . ($withSupplier ? ' from ' . ($purchase->supplier?->name ?? 'unknown supplier') : '');
    }

    private function amount($value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }
}
