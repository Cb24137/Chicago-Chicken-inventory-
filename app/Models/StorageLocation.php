<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class StorageLocation extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'type',
        'description',
        'is_active',
        // Legacy item count from before inventory assignments existed. It has
        // no unit and is not linked to stock, so it is kept for reference only.
        'quantity',
        'capacity',
        'capacity_unit',
        'min_temperature',
        'max_temperature',
    ];

    // Fields the edit form saves (their values make up version())
    public const EDITABLE = [
        'name', 'type', 'description', 'is_active', 'quantity',
        'capacity', 'capacity_unit', 'min_temperature', 'max_temperature',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'quantity' => 'integer',
            'capacity' => 'decimal:2',
            'min_temperature' => 'decimal:1',
            'max_temperature' => 'decimal:1',
        ];
    }

    // Storage types from config/storage.php, e.g. ['Freezer', 'Refrigerator', 'Dry Storage']
    public static function types(): array
    {
        return array_keys(config('storage.types', []));
    }

    // Types that support temperature limits and readings
    public static function temperatureTypes(): array
    {
        return array_keys(array_filter(config('storage.types', []), fn (array $type) => $type['temperature'] ?? false));
    }

    // Inventory items kept here (Module 1 items with their quantities)
    public function assignments(): HasMany
    {
        return $this->hasMany(StorageAssignment::class);
    }

    public function temperatureReadings(): HasMany
    {
        return $this->hasMany(StorageTemperatureReading::class);
    }

    // Most recent reading by the time it was taken (not when it was typed in)
    public function latestTemperatureReading(): HasOne
    {
        return $this->hasOne(StorageTemperatureReading::class)->latestOfMany('recorded_at');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function isTemperatureMonitored(): bool
    {
        return in_array($this->type, self::temperatureTypes(), true);
    }

    public function hasTemperatureLimits(): bool
    {
        return $this->min_temperature !== null || $this->max_temperature !== null;
    }

    public function hasCapacity(): bool
    {
        return $this->capacity !== null && $this->capacity_unit !== null && (float) $this->capacity > 0;
    }

    // Compare a temperature with this location's limits:
    // 'below', 'above', 'within' or 'no_limits'
    public function temperatureStatus(float $temperature): string
    {
        return match (true) {
            ! $this->hasTemperatureLimits() => 'no_limits',
            $this->min_temperature !== null && $temperature < (float) $this->min_temperature => 'below',
            $this->max_temperature !== null && $temperature > (float) $this->max_temperature => 'above',
            default => 'within',
        };
    }

    // e.g. "-25 °C to -18 °C", "-18 °C or colder", "Not set"
    public function temperatureLimitsLabel(): string
    {
        return StorageTemperatureReading::rangeLabel($this->min_temperature, $this->max_temperature);
    }

    // e.g. "100 kg"
    public function capacityLabel(): string
    {
        return $this->hasCapacity()
            ? StorageAssignment::formatQuantity($this->capacity, $this->capacity_unit)
            : 'Not set';
    }

    // Fingerprint of everything the edit form can change. The edit form sends
    // the version it was opened with; a save is refused if the location was
    // changed in the meantime (StorageLocationController::update), so an old
    // form cannot silently undo someone else's change.
    public function version(): string
    {
        return hash('sha256', json_encode(
            collect(self::EDITABLE)->mapWithKeys(fn (string $field) => [$field => $this->getAttribute($field)])->all()
        ));
    }
}
