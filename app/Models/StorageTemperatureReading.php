<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// A temperature recorded by hand by a member of staff. The system has no
// connected sensors; every reading is entered manually.
class StorageTemperatureReading extends Model
{
    // Status => label
    public const STATUSES = [
        'within' => 'Within limits',
        'above' => 'Above maximum',
        'below' => 'Below minimum',
        'no_limits' => 'No limits set',
    ];

    protected $fillable = [
        'storage_location_id',
        'temperature',
        'recorded_at',
        'min_limit',
        'max_limit',
        'status',
        'notes',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'temperature' => 'decimal:1',
            'recorded_at' => 'datetime',
            'min_limit' => 'decimal:1',
            'max_limit' => 'decimal:1',
        ];
    }

    public function storageLocation(): BelongsTo
    {
        return $this->belongsTo(StorageLocation::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isWarning(): bool
    {
        return in_array($this->status, ['above', 'below'], true);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst($this->status);
    }

    public function temperatureLabel(): string
    {
        return self::format($this->temperature);
    }

    // The limits that applied when this reading was taken
    public function limitsLabel(): string
    {
        return self::rangeLabel($this->min_limit, $this->max_limit);
    }

    // e.g. "-25 °C to -18 °C", "-18 °C or colder", "0 °C or warmer", "Not set"
    public static function rangeLabel(string|float|null $min, string|float|null $max): string
    {
        $min = $min !== null ? self::format($min) : null;
        $max = $max !== null ? self::format($max) : null;

        return match (true) {
            $min !== null && $max !== null => "{$min} to {$max}",
            $max !== null => "{$max} or colder",
            $min !== null => "{$min} or warmer",
            default => 'Not set',
        };
    }

    // e.g. "-18 °C", "3.5 °C"
    public static function format(string|float|int|null $temperature): string
    {
        // "+ 0.0" turns -0.0 into 0.0 so it is never shown as "-0 °C"
        $value = round((float) $temperature, 1) + 0.0;

        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.') . ' °C';
    }
}
