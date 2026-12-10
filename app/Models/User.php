<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    // Role (stored value => label shown in the top bar)
    public const ROLES = [
        'admin' => 'Administrator',
        'staff' => 'Staff',
        'supplier' => 'Supplier',
    ];

    // Roles that work inside Chicago Chicken City (not suppliers)
    public const INTERNAL_ROLES = ['admin', 'staff'];

    // role, supplier_id and is_active are set explicitly by administrators,
    // never mass assigned from a form
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    // Matches the database default, so new accounts are active right away
    protected $attributes = [
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    // A supplier account belongs to one supplier record
    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isStaff(): bool
    {
        return $this->role === 'staff';
    }

    public function isSupplier(): bool
    {
        return $this->role === 'supplier';
    }

    public function roleLabel(): string
    {
        return self::ROLES[$this->role] ?? ucfirst((string) $this->role);
    }

    // Route name of this user's own dashboard
    public function homeRoute(): string
    {
        return $this->isSupplier() ? 'supplier.dashboard' : 'dashboard';
    }

    // Active administrators and staff
    public function scopeInternal(Builder $query): Builder
    {
        return $query->whereIn('role', self::INTERNAL_ROLES)->where('is_active', true);
    }
}
