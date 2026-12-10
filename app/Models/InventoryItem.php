<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class InventoryItem extends Model
{
    public const CATEGORIES = ['Food', 'Beverage', 'Packaging', 'Other'];

    // Units of measurement (also used for storage capacity in Module 3)
    public const UNITS = ['kg', 'litre', 'pcs'];

    // Stock status filter value => label
    public const STOCK_STATUSES = [
        'in_stock' => 'In stock',
        'restock' => 'Low or out of stock',
        'low' => 'Low stock',
        'out' => 'Out of stock',
    ];

    protected $fillable = [
        'item_name',
        'category',
        'unit',
        'quantity',
        'minimum_stock',
        'unit_price',
    ];

    protected $casts = [
        'quantity' => 'decimal:2',
        'minimum_stock' => 'decimal:2',
        'unit_price' => 'decimal:2',
    ];

    // Purchase order lines (Module 2) for this item
    public function purchaseItems()
    {
        return $this->hasMany(PurchaseItem::class);
    }

    // Storage locations holding this item (Module 3)
    public function storageAssignments()
    {
        return $this->hasMany(StorageAssignment::class);
    }

    // Total kept in storage locations. Uses the "assigned_quantity" sum when
    // the query loaded it (withAssignedQuantity), otherwise asks the database.
    public function assignedQuantity(): float
    {
        return (float) (array_key_exists('assigned_quantity', $this->attributes)
            ? $this->attributes['assigned_quantity']
            : $this->storageAssignments()->sum('quantity'));
    }

    // Stock not yet assigned to any storage location (never below zero)
    public function unassignedQuantity(): float
    {
        return max(0, round((float) $this->quantity - $this->assignedQuantity(), 2));
    }

    // Adds an "assigned_quantity" column without one query per item
    public function scopeWithAssignedQuantity(Builder $query): Builder
    {
        return $query->withSum('storageAssignments as assigned_quantity', 'quantity');
    }

    // Items with stock that is not assigned to any storage location yet
    public function scopeWithUnassignedStock(Builder $query): Builder
    {
        return $query->whereRaw(
            'quantity > (select coalesce(sum(storage_assignments.quantity), 0) from storage_assignments where storage_assignments.inventory_item_id = inventory_items.id)'
        );
    }

    // Items at or below their minimum stock level (includes out of stock)
    public function scopeLowStock(Builder $query): Builder
    {
        return $query->whereColumn('quantity', '<=', 'minimum_stock');
    }

    // Filter by one of the STOCK_STATUSES keys
    public function scopeStockStatus(Builder $query, ?string $status): Builder
    {
        return match ($status) {
            'restock' => $query->lowStock(),
            'out' => $query->where('quantity', '<=', 0),
            'low' => $query->lowStock()->where('quantity', '>', 0),
            'in_stock' => $query->whereColumn('quantity', '>', 'minimum_stock'),
            default => $query,
        };
    }

    // 'out' when nothing is left, 'low' at or below the minimum, otherwise null
    public function stockLevel(): ?string
    {
        if ((float) $this->quantity <= 0) {
            return 'out';
        }

        return (float) $this->quantity <= (float) $this->minimum_stock ? 'low' : null;
    }
}
