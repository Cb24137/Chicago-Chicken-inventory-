<?php

namespace Tests\Unit\Storage;

use App\Models\StorageAssignment;
use App\Models\StorageLocation;
use App\Support\CapacityUsage;
use PHPUnit\Framework\TestCase;

// Module 3 capacity rule: only compatible units are ever compared
class CapacityUsageTest extends TestCase
{
    private function usage(array $location, array $totals, int $warning = 80): CapacityUsage
    {
        return CapacityUsage::for(new StorageLocation($location), $totals, $warning);
    }

    public function test_usage_is_calculated_in_the_capacity_unit(): void
    {
        $usage = $this->usage(['capacity' => 100, 'capacity_unit' => 'kg'], ['kg' => 70]);

        $this->assertSame([CapacityUsage::OK, 70.0, 70.0], [$usage->status, $usage->percent, $usage->used]);
        $this->assertSame('70 kg of 100 kg (70%)', $usage->label());
        $this->assertFalse($usage->needsAttention());
    }

    public function test_warning_and_over_capacity_levels(): void
    {
        $this->assertSame(CapacityUsage::WARNING, $this->usage(['capacity' => 100, 'capacity_unit' => 'kg'], ['kg' => 80])->status);
        $this->assertSame(CapacityUsage::OK, $this->usage(['capacity' => 100, 'capacity_unit' => 'kg'], ['kg' => 80], 90)->status, 'Threshold is configurable');
        $this->assertSame(CapacityUsage::WARNING, $this->usage(['capacity' => 200, 'capacity_unit' => 'litre'], ['litre' => 200])->status, 'Exactly full');

        $over = $this->usage(['capacity' => 10, 'capacity_unit' => 'kg'], ['kg' => 12]);
        $this->assertSame([CapacityUsage::OVER, 120.0, 100.0], [$over->status, $over->percent, $over->meterPercent()]);
    }

    public function test_mixed_units_are_never_added_together(): void
    {
        $usage = $this->usage(['capacity' => 100, 'capacity_unit' => 'kg'], ['kg' => 70, 'pcs' => 50]);

        $this->assertSame(CapacityUsage::MIXED, $usage->status);
        $this->assertNull($usage->percent);
        $this->assertSame(['pcs' => 50], $usage->otherUnits);
        $this->assertFalse($usage->needsAttention(), 'No warning can be given without a reliable figure');
    }

    public function test_empty_locations_and_missing_capacity(): void
    {
        $this->assertSame(0.0, $this->usage(['capacity' => 100, 'capacity_unit' => 'kg'], [])->percent);
        $this->assertSame(0.0, $this->usage(['capacity' => 100, 'capacity_unit' => 'kg'], ['pcs' => 0])->percent, 'Zero quantities are ignored');
        $this->assertSame(CapacityUsage::NOT_SET, $this->usage([], ['kg' => 5])->status);
        $this->assertSame(CapacityUsage::NOT_SET, $this->usage(['capacity' => 100], ['kg' => 5])->status, 'A capacity needs a unit');
    }

    public function test_quantities_are_formatted_without_trailing_zeros(): void
    {
        $this->assertSame('20 kg', StorageAssignment::formatQuantity('20.00', 'kg'));
        $this->assertSame('2.5 litre', StorageAssignment::formatQuantity(2.5, 'litre'));
        $this->assertSame('1,250 pcs', StorageAssignment::formatQuantity('1250.00', 'pcs'));
    }
}
