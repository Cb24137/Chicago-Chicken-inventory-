<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Supplier extends Model
{
    use HasFactory;

    // The old quantity, unit and total_cost columns are kept in the
    // database for historical records, but are no longer edited here.
    // Order quantities and costs now belong to purchase orders.
    protected $fillable = [
        'name',
        'phone',
        'email',
        'address',
        'products_supplied',
    ];

    protected $casts = [
        'quantity' => 'decimal:2',
        'total_cost' => 'decimal:2',
    ];

    public function purchases()
    {
        return $this->hasMany(Purchase::class);
    }

    // Supplier portal login (at most one per supplier)
    public function account()
    {
        return $this->hasOne(User::class)->where('role', 'supplier');
    }

    // Order counts for the supplier dashboard, in one query.
    // "pending" excludes cancelled orders, which need no answer.
    public function approvalStats(): array
    {
        $row = $this->purchases()->toBase()
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw("SUM(CASE WHEN approval_status = 'pending' AND status <> 'cancelled' THEN 1 ELSE 0 END) AS pending")
            ->selectRaw("SUM(CASE WHEN approval_status = 'approved' THEN 1 ELSE 0 END) AS approved")
            ->selectRaw("SUM(CASE WHEN approval_status = 'rejected' THEN 1 ELSE 0 END) AS rejected")
            ->first();

        return [
            'total' => (int) $row->total,
            'pending' => (int) $row->pending,
            'approved' => (int) $row->approved,
            'rejected' => (int) $row->rejected,
        ];
    }
}
