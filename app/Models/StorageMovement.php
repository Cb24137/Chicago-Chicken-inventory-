<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// One stock movement into, between or out of storage locations.
// Written only by App\Services\Storage\StorageAllocation; never edited afterwards.
class StorageMovement extends Model
{
    // Movement type => label
    public const TYPES = [
        'assigned' => 'Assigned',
        'transferred' => 'Transferred',
        'corrected' => 'Quantity corrected',
        'removed' => 'Removed from location',
    ];

    protected $fillable = [
        'type',
        'inventory_item_id',
        'item_name',
        'unit',
        'from_location_id',
        'from_location_name',
        'to_location_id',
        'to_location_name',
        'quantity',
        'quantity_before',
        'quantity_after',
        'reason',
        'user_id',
        'request_token',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'quantity_before' => 'decimal:2',
            'quantity_after' => 'decimal:2',
        ];
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    public function fromLocation(): BelongsTo
    {
        return $this->belongsTo(StorageLocation::class, 'from_location_id');
    }

    public function toLocation(): BelongsTo
    {
        return $this->belongsTo(StorageLocation::class, 'to_location_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // Movements into or out of one location
    public function scopeForLocation(Builder $query, int $locationId): Builder
    {
        return $query->where(fn ($query) => $query
            ->where('from_location_id', $locationId)
            ->orWhere('to_location_id', $locationId));
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? ucfirst($this->type);
    }

    // e.g. "5 kg"
    public function quantityLabel(): string
    {
        return StorageAssignment::formatQuantity($this->quantity, $this->unit);
    }

    // Signed change at the location, e.g. "+20 kg" or "-2 kg" (transfers have no sign)
    public function changeLabel(): string
    {
        $sign = match (true) {
            $this->type === 'transferred' => '',
            $this->isDecrease() => '-',
            default => '+',
        };

        return $sign . $this->quantityLabel();
    }

    // Corrections and removals that lowered the location's quantity
    public function isDecrease(): bool
    {
        return $this->quantity_before !== null && $this->quantity_after !== null
            && (float) $this->quantity_after < (float) $this->quantity_before;
    }

    // Plain-language summary used in the activity log
    public function summary(): string
    {
        $amount = $this->quantityLabel();

        return match ($this->type) {
            'assigned' => "Assigned {$amount} of {$this->item_name} to {$this->to_location_name}",
            'transferred' => "Transferred {$amount} of {$this->item_name} from {$this->from_location_name} to {$this->to_location_name}",
            'removed' => "Removed {$amount} of {$this->item_name} from {$this->from_location_name}",
            default => "Corrected {$this->item_name} at " . ($this->to_location_name ?? $this->from_location_name)
                . ' from ' . StorageAssignment::formatQuantity($this->quantity_before, $this->unit)
                . ' to ' . StorageAssignment::formatQuantity($this->quantity_after, $this->unit),
        };
    }
}
