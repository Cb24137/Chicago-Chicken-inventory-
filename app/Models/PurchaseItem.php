<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// One product line of a purchase order. The unit price is captured from the
// inventory item when the line is added, so later price changes never alter
// the order's total.
class PurchaseItem extends Model
{
    protected $fillable = [
        'inventory_item_id',
        'item_name',
        'quantity',
        'unit',
        'unit_price',
        'subtotal',
        'stock_added_quantity',
    ];

    protected $casts = [
        'quantity' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'stock_added_quantity' => 'decimal:2',
    ];

    public function purchase()
    {
        return $this->belongsTo(Purchase::class);
    }

    public function inventoryItem()
    {
        return $this->belongsTo(InventoryItem::class);
    }

    public function isPriced(): bool
    {
        return $this->subtotal !== null;
    }

    /**
     * Quantity × unit price, rounded to the sen, as a "123.45" string.
     * Worked out in whole sen so no floating-point error creeps into money.
     */
    public static function calculateSubtotal(string|float|int $quantity, string|float|int $unitPrice): string
    {
        $hundredths = (int) round((float) $quantity * 100);   // quantities have 2 decimals
        $sen = (int) round((float) $unitPrice * 100);

        return self::formatSen(intdiv($hundredths * $sen + 50, 100));
    }

    // Sum of "123.45" amounts as a "123.45" string
    public static function sumAmounts(iterable $amounts): string
    {
        $sen = 0;

        foreach ($amounts as $amount) {
            $sen += (int) round((float) $amount * 100);
        }

        return self::formatSen($sen);
    }

    private static function formatSen(int $sen): string
    {
        return sprintf('%d.%02d', intdiv($sen, 100), $sen % 100);
    }

    // e.g. "2 kg"
    public function quantityLabel(): string
    {
        return (float) $this->quantity . ' ' . Purchase::unitShort($this->unit);
    }
}
