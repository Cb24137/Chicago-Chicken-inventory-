<?php

namespace App\Support;

use App\Models\StorageAssignment;
use App\Models\StorageLocation;

/**
 * How full one storage location is, compared with its recorded capacity.
 *
 * Usage is only calculated when every item in the location is measured in
 * the capacity's unit. kg, litres and pieces are never added together: a
 * location holding other units reports "mixed" and no percentage.
 */
final class CapacityUsage
{
    public const NOT_SET = 'not_set';
    public const MIXED = 'mixed';
    public const OK = 'ok';
    public const WARNING = 'warning';
    public const OVER = 'over';

    /**
     * @param  array<string, float>  $otherUnits  quantities stored in units other than the capacity unit
     */
    private function __construct(
        public readonly string $status,
        public readonly ?float $capacity,
        public readonly ?string $unit,
        public readonly float $used,
        public readonly ?float $percent,
        public readonly array $otherUnits = [],
    ) {
    }

    /**
     * @param  array<string, float>  $unitTotals  e.g. ['kg' => 70.0, 'pcs' => 50.0]
     */
    public static function for(StorageLocation $location, array $unitTotals, int $warningPercent): self
    {
        $unitTotals = array_filter($unitTotals, fn ($quantity) => (float) $quantity > 0);

        if (! $location->hasCapacity()) {
            return new self(self::NOT_SET, null, null, 0.0, null);
        }

        $capacity = (float) $location->capacity;
        $unit = $location->capacity_unit;
        $used = (float) ($unitTotals[$unit] ?? 0);
        $otherUnits = array_diff_key($unitTotals, [$unit => true]);

        if ($otherUnits !== []) {
            return new self(self::MIXED, $capacity, $unit, $used, null, $otherUnits);
        }

        $percent = round($used / $capacity * 100, 1);

        $status = match (true) {
            $percent > 100 => self::OVER,
            $percent >= $warningPercent => self::WARNING,
            default => self::OK,
        };

        return new self($status, $capacity, $unit, $used, $percent);
    }

    public function isMeasurable(): bool
    {
        return $this->percent !== null;
    }

    public function needsAttention(): bool
    {
        return in_array($this->status, [self::WARNING, self::OVER], true);
    }

    // Meter width, capped at 100%
    public function meterPercent(): float
    {
        return min(100, max(0, (float) $this->percent));
    }

    // e.g. "70 kg of 100 kg (70%)"
    public function label(): string
    {
        return match ($this->status) {
            self::NOT_SET => 'Capacity not set',
            self::MIXED => 'Utilisation unavailable: also holds ' . implode(', ', array_keys($this->otherUnits)) . ' items',
            default => StorageAssignment::formatQuantity($this->used, $this->unit)
                . ' of ' . StorageAssignment::formatQuantity($this->capacity, $this->unit)
                . ' (' . rtrim(rtrim(number_format($this->percent, 1), '0'), '.') . '%)',
        };
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::OVER => 'Over capacity',
            self::WARNING => 'Near capacity',
            self::OK => 'Within capacity',
            self::MIXED => 'Mixed units',
            default => 'Not set',
        };
    }
}
