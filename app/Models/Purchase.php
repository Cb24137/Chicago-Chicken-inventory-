<?php

namespace App\Models;

use App\Services\AlertService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Purchase extends Model
{
    use HasFactory;

    // Purchase order statuses (stored value => label)
    public const STATUSES = [
        'pending' => 'Pending',
        'ordered' => 'Ordered',
        'received' => 'Received',
        'cancelled' => 'Cancelled',
    ];

    // Supplier approval, separate from the fulfilment status above.
    // NULL means the order was placed before supplier approval existed.
    public const APPROVAL_STATUSES = [
        'pending' => 'Pending',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
    ];

    // Units of measurement (stored value => label)
    public const UNITS = [
        'kg' => 'Kilograms (kg)',
        'g' => 'Grams (g)',
        'litres' => 'Litres (L)',
        'ml' => 'Millilitres (mL)',
        'pieces' => 'Pieces',
        'boxes' => 'Boxes',
        'bottles' => 'Bottles',
    ];

    // Short unit names for quantities, e.g. "2 kg", "5 L", "12 pcs"
    public const UNIT_SHORT = [
        'kg' => 'kg',
        'g' => 'g',
        'litres' => 'L',
        'ml' => 'mL',
        'pieces' => 'pcs',
        'boxes' => 'boxes',
        'bottles' => 'bottles',
    ];

    // Order units that can be added to each Module 1 inventory unit,
    // with the multiplier used to convert them (e.g. 500 g = 0.5 kg)
    public const INVENTORY_UNIT_FACTORS = [
        'kg' => ['kg' => 1, 'g' => 0.001],
        'litre' => ['litres' => 1, 'ml' => 0.001],
        'pcs' => ['pieces' => 1],
    ];

    // New order lines are ordered in the inventory item's own unit
    public const ORDER_UNIT_FOR_STOCK_UNIT = [
        'kg' => 'kg',
        'litre' => 'litres',
        'pcs' => 'pieces',
    ];

    // Order-level fields. The products are in purchase_items; the old
    // single-item columns (item_name, quantity, unit, unit_price,
    // inventory_item_id) are a read-only copy for orders made before
    // multi-item orders, and are no longer written.
    protected $fillable = [
        'supplier_id',
        'total_cost',
        'purchase_date',
        'status',
        'notes',
        'expiry_date',
    ];

    // New orders wait for the supplier's answer. The approval columns are
    // not fillable: only the supplier's decision (SupplierApproval) and a
    // staff resubmission change them.
    protected $attributes = [
        'status' => 'pending',
        'approval_status' => 'pending',
    ];

    protected $casts = [
        'quantity' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'total_cost' => 'decimal:2',
        'stock_added_quantity' => 'decimal:2',
        'purchase_date' => 'date',
        'received_at' => 'datetime',
        'stock_added_at' => 'datetime',
        'expiry_date' => 'date',
        'expiry_alert_sent_at' => 'datetime',
        'approval_responded_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (Purchase $purchase) {
            // Remember when an order was marked as received
            if ($purchase->isDirty('status')) {
                $purchase->received_at = $purchase->status === 'received'
                    ? ($purchase->received_at ?? now())
                    : null;
            }

            // A new or changed expiry date gets a fresh expiry alert
            if ($purchase->isDirty('expiry_date')) {
                $purchase->expiry_alert_sent_at = null;
            }
        });

        // Give every new order a unique number, e.g. PO-2026-00012
        static::created(function (Purchase $purchase) {
            if (! $purchase->po_number) {
                $purchase->po_number = sprintf(
                    'PO-%s-%05d',
                    $purchase->created_at->format('Y'),
                    $purchase->id
                );
                $purchase->saveQuietly();
            }
        });
    }

    // Each purchase belongs to one supplier
    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    // The products on this order (one or more lines)
    public function items()
    {
        return $this->hasMany(PurchaseItem::class)->orderBy('id');
    }

    /**
     * Save an order and its lines together. Each line needs
     * inventory_item_id, item_name, quantity, unit and unit_price; its
     * subtotal and the order total are worked out here.
     */
    public static function createWithItems(array $attributes, array $lines): self
    {
        return DB::transaction(function () use ($attributes, $lines) {
            $lines = array_map(fn (array $line) => $line + [
                'subtotal' => isset($line['unit_price'])
                    ? PurchaseItem::calculateSubtotal($line['quantity'], $line['unit_price'])
                    : null,
            ], $lines);

            $priced = ! in_array(null, array_column($lines, 'subtotal'), true);

            $order = new static($attributes);
            $order->total_cost = $priced ? PurchaseItem::sumAmounts(array_column($lines, 'subtotal')) : null;
            $order->save();
            $order->items()->createMany($lines);

            return $order->setRelation('items', $order->items()->get());
        });
    }

    // Supplier account that approved or rejected the order
    public function approvalResponder()
    {
        return $this->belongsTo(User::class, 'approval_responded_by');
    }

    public function scopeNotCancelled(Builder $query): Builder
    {
        return $query->where('status', '!=', 'cancelled');
    }

    public function scopeForSupplier(Builder $query, int $supplierId): Builder
    {
        return $query->where('supplier_id', $supplierId);
    }

    // No price recorded (only possible for orders made before prices were
    // taken from the inventory)
    public function scopeUnpriced(Builder $query): Builder
    {
        return $query->whereNull('total_cost');
    }

    // Waiting for the supplier's answer. Only orders not yet ordered can be
    // answered: cancelled orders need no answer, and an order that has been
    // ordered or received can no longer be approved or rejected.
    public function scopeAwaitingApproval(Builder $query): Builder
    {
        return $query->where('approval_status', 'pending')->where('status', 'pending');
    }

    // Pending or ordered: goods still to be received
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', ['pending', 'ordered']);
    }

    // Received deliveries that expired in the last 7 days or expire within
    // the alert window (config/inventory.php)
    public function scopeExpiryWatch(Builder $query): Builder
    {
        return $query->where('status', 'received')
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '>=', today()->subDays(7)->toDateString())
            ->whereDate('expiry_date', '<=', today()->addDays(config('inventory.expiry_alert_days'))->toDateString());
    }

    // Days until the delivery expires (negative once expired), or null
    public function daysUntilExpiry(): ?int
    {
        return $this->expiry_date
            ? (int) today()->diffInDays($this->expiry_date->copy()->startOfDay(), false)
            : null;
    }

    public function isPriced(): bool
    {
        return $this->total_cost !== null;
    }

    public static function unitShort(?string $unit): string
    {
        return self::UNIT_SHORT[$unit] ?? (string) $unit;
    }

    // "Chicken Breast, Tomatoes and Cooking Oil" (at most $limit names)
    public function itemNames(int $limit = 3): string
    {
        $names = $this->items->pluck('item_name');

        if ($names->count() <= $limit) {
            return $names->count() > 1
                ? $names->slice(0, -1)->implode(', ') . ' and ' . $names->last()
                : (string) $names->first();
        }

        $more = $names->count() - $limit;

        return $names->take($limit)->implode(', ') . ' and ' . $more . ' more';
    }

    // One item: "Chicken Breast · 2 kg"; several: "3 items — Chicken Breast, Tomatoes, Cooking Oil"
    public function itemsSummary(): string
    {
        $items = $this->items;

        if ($items->count() === 1) {
            return $items->first()->item_name . ' · ' . $items->first()->quantityLabel();
        }

        return $items->count() . ' items — ' . $items->take(3)->pluck('item_name')->implode(', ')
            . ($items->count() > 3 ? ', …' : '');
    }

    // Item summary plus the total, e.g. for the supplier's confirmation dialog
    public function summaryText(): string
    {
        return $this->itemsSummary()
            . ($this->isPriced() ? ' · RM ' . number_format((float) $this->total_cost, 2) : '');
    }

    // Convert an order quantity into an inventory item's unit.
    // Returns null when the two units cannot be converted.
    public static function convertToInventoryUnit(float $quantity, string $orderUnit, string $inventoryUnit): ?float
    {
        $factor = self::INVENTORY_UNIT_FACTORS[$inventoryUnit][$orderUnit] ?? null;

        return $factor === null ? null : round($quantity * $factor, 2);
    }

    // Order units that can be received into the given inventory unit
    public static function compatibleUnits(string $inventoryUnit): array
    {
        return array_keys(self::INVENTORY_UNIT_FACTORS[$inventoryUnit] ?? []);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst((string) $this->status);
    }

    public function approvalLabel(): string
    {
        return self::APPROVAL_STATUSES[$this->approval_status] ?? 'Before supplier approval';
    }

    // Same rule as scopeAwaitingApproval()
    public function isAwaitingApproval(): bool
    {
        return $this->approval_status === 'pending' && $this->status === 'pending';
    }

    public function isApproved(): bool
    {
        return $this->approval_status === 'approved';
    }

    public function isRejected(): bool
    {
        return $this->approval_status === 'rejected';
    }

    public function hasAddedStock(): bool
    {
        return $this->stock_added_at !== null;
    }

    /**
     * The supplier has approved the order, so it may be ordered and received.
     *
     * Orders with no approval record (NULL) were placed before supplier
     * approval existed and keep working as before. New orders can never be
     * NULL: approval_status is not fillable and defaults to 'pending' in the
     * model and the database, so they always wait for the supplier.
     */
    public function isClearedForFulfilment(): bool
    {
        return $this->approval_status === 'approved' || $this->approval_status === null;
    }

    // Only an order the supplier approved (or a legacy order) can be received.
    // A pending order waits for the supplier; a rejected one must be revised
    // and resubmitted, or cancelled.
    public function canBeReceived(): bool
    {
        return in_array($this->status, ['pending', 'ordered'], true) && $this->isClearedForFulfilment();
    }

    public function canBeMarkedOrdered(): bool
    {
        return $this->status === 'pending' && $this->isClearedForFulfilment();
    }

    // Received orders are part of the stock history and stay as they are
    public function canBeCancelled(): bool
    {
        return in_array($this->status, ['pending', 'ordered'], true);
    }

    // Lines that cannot be added to their inventory item's stock (e.g. an
    // older line ordered in boxes for an item stocked in kg)
    public function incompatibleItems()
    {
        return $this->items->filter(fn (PurchaseItem $line) => $line->inventoryItem
            && self::convertToInventoryUnit(1, $line->unit, $line->inventoryItem->unit) === null);
    }

    /**
     * Add every linked line's quantity to its inventory item's stock.
     *
     * Runs only for received orders, and only once per order. Lines without
     * an inventory item are skipped. Returns what was added:
     * [['name' => 'Chicken Breast', 'quantity' => 2.0, 'unit' => 'kg'], ...]
     */
    public function addReceivedStock(): array
    {
        if ($this->status !== 'received' || $this->hasAddedStock()) {
            return [];
        }

        $lines = $this->items()->with('inventoryItem')->get()
            ->map(fn (PurchaseItem $line) => [
                $line,
                $line->inventoryItem
                    ? self::convertToInventoryUnit((float) $line->quantity, $line->unit, $line->inventoryItem->unit)
                    : null,
            ])
            ->filter(fn (array $pair) => $pair[1] !== null);

        if ($lines->isEmpty()) {
            return [];
        }

        return DB::transaction(function () use ($lines) {
            $now = now();

            // Claim the order first so it can never add stock twice,
            // even if "receive" is submitted twice at the same time.
            $claimed = static::whereKey($this->getKey())
                ->whereNull('stock_added_at')
                ->update(['stock_added_at' => $now]);

            if ($claimed === 0) {
                return [];
            }

            $added = [];

            foreach ($lines as [$line, $quantity]) {
                $item = $line->inventoryItem;

                InventoryItem::whereKey($item->getKey())->increment('quantity', $quantity);
                $line->forceFill(['stock_added_quantity' => $quantity])->save();

                // Restocked items get their low-stock alert re-armed
                app(AlertService::class)->checkStock($item->fresh());

                ActivityLog::record(
                    'inventory',
                    'received',
                    $item,
                    sprintf(
                        'Received %s %s of “%s” into stock from %s',
                        rtrim(rtrim(number_format($quantity, 2, '.', ''), '0'), '.'),
                        $item->unit,
                        $item->item_name,
                        $this->po_number
                    )
                );

                $added[] = ['name' => $item->item_name, 'quantity' => $quantity, 'unit' => $item->unit];
            }

            $this->forceFill(['stock_added_at' => $now])->syncOriginal();
            $this->unsetRelation('items');

            return $added;
        });
    }
}
