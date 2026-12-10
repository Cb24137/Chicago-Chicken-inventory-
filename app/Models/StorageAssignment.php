<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// How much of one inventory item (Module 1) is kept in one storage
// location. The quantity is in the inventory item's own unit. Create and
// change assignments through App\Services\Storage\StorageAllocation so the totals
// are checked and every change is recorded in the movement history.
class StorageAssignment extends Model
{
    protected $fillable = [
        'inventory_item_id',
        'storage_location_id',
        'quantity',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
        ];
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    public function storageLocation(): BelongsTo
    {
        return $this->belongsTo(StorageLocation::class);
    }

    // e.g. "20 kg"
    public function quantityLabel(): string
    {
        return self::formatQuantity($this->quantity, $this->inventoryItem?->unit);
    }

    // "20 kg", "2.5 litre", "50 pcs" (no trailing zeros)
    public static function formatQuantity(string|float|int|null $quantity, ?string $unit): string
    {
        $number = rtrim(rtrim(number_format((float) $quantity, 2, '.', ','), '0'), '.');

        return trim($number . ' ' . $unit);
    }
}
