<?php

namespace App\Services\Storage;

use App\Models\InventoryItem;
use App\Models\StorageAssignment;
use App\Models\StorageLocation;
use App\Support\CapacityUsage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Module 3: read-only figures for the storage summary cards, capacity
 * meters and storage alerts. Everything is calculated from the database;
 * quantities are always grouped by unit and kg, litres and pieces are never
 * added together.
 */
class StorageMonitor
{
    public function warningPercent(): int
    {
        return (int) config('storage.capacity_warning_percent', 80);
    }

    /**
     * Assigned stock per location and unit, in one grouped query.
     *
     * @param  iterable<int>|null  $locationIds  null for every location
     * @return Collection<int, array{units: array<string, float>, items: int}>  keyed by location id
     */
    public function unitTotals(?iterable $locationIds = null): Collection
    {
        $ids = $locationIds === null ? null : collect($locationIds)->all();

        if ($ids === []) {
            return collect();
        }

        return DB::table('storage_assignments')
            ->join('inventory_items', 'inventory_items.id', '=', 'storage_assignments.inventory_item_id')
            ->when($ids !== null, fn ($query) => $query->whereIn('storage_assignments.storage_location_id', $ids))
            ->groupBy('storage_assignments.storage_location_id', 'inventory_items.unit')
            ->select('storage_assignments.storage_location_id', 'inventory_items.unit')
            ->selectRaw('SUM(storage_assignments.quantity) AS total, COUNT(*) AS items')
            ->get()
            ->groupBy('storage_location_id')
            ->map(fn (Collection $rows) => [
                'units' => $rows->mapWithKeys(fn ($row) => [$row->unit => (float) $row->total])->sortKeys()->all(),
                'items' => (int) $rows->sum('items'),
            ]);
    }

    public function capacity(StorageLocation $location, array $unitTotals): CapacityUsage
    {
        return CapacityUsage::for($location, $unitTotals, $this->warningPercent());
    }

    // Ids of locations that are near or over capacity (for the overview filter)
    public function capacityWarningLocationIds(): array
    {
        $locations = StorageLocation::whereNotNull('capacity')->whereNotNull('capacity_unit')->get();
        $totals = $this->unitTotals($locations->modelKeys());

        return $locations
            ->filter(fn (StorageLocation $location) => $this->capacity($location, $totals->get($location->id)['units'] ?? [])->needsAttention())
            ->modelKeys();
    }

    /**
     * Storage issues that need staff attention, most serious first:
     *  - capacity: near (warning) or over (critical) the recorded capacity
     *  - temperature: the latest manual reading was outside the limits
     *  - inactive_stock: an inactive location still holds assigned stock
     *
     * @param  Collection<int, StorageLocation>|null  $locations  with latestTemperatureReading loaded
     * @return Collection<int, array{kind: string, severity: string, location: StorageLocation, message: string}>
     */
    public function alerts(?Collection $locations = null, ?Collection $totals = null): Collection
    {
        $locations ??= StorageLocation::with('latestTemperatureReading')->orderBy('name')->get();
        $totals ??= $this->unitTotals();

        $alerts = collect();

        foreach ($locations as $location) {
            $stored = $totals->get($location->id);
            $usage = $this->capacity($location, $stored['units'] ?? []);

            if ($usage->needsAttention()) {
                $alerts->push([
                    'kind' => 'capacity',
                    'severity' => $usage->status === CapacityUsage::OVER ? 'critical' : 'warning',
                    'location' => $location,
                    'message' => $usage->status === CapacityUsage::OVER
                        ? "{$location->name} is over capacity: {$usage->label()}."
                        : "{$location->name} is nearly full: {$usage->label()}.",
                ]);
            }

            $reading = $location->latestTemperatureReading;

            if ($reading?->isWarning()) {
                $limit = $reading->status === 'above'
                    ? 'above the maximum of ' . $reading::format($reading->max_limit)
                    : 'below the minimum of ' . $reading::format($reading->min_limit);

                $alerts->push([
                    'kind' => 'temperature',
                    'severity' => 'critical',
                    'location' => $location,
                    'message' => "{$location->name}: the latest manual reading, {$reading->temperatureLabel()} on {$reading->recorded_at->format('d M Y, g:i A')}, is {$limit}.",
                ]);
            }

            if (! $location->is_active && $stored) {
                $alerts->push([
                    'kind' => 'inactive_stock',
                    'severity' => 'warning',
                    'location' => $location,
                    'message' => "{$location->name} is inactive but still holds {$stored['items']} " . str('item')->plural($stored['items'])
                        . '. Transfer them to an active location.',
                ]);
            }
        }

        return $alerts->sortBy(fn (array $alert) => $alert['severity'] === 'critical' ? 0 : 1)->values();
    }

    // Figures for the overview's summary cards (not affected by filters)
    public function summary(): array
    {
        $locations = StorageLocation::with('latestTemperatureReading')->orderBy('name')->get();
        $totals = $this->unitTotals();
        $alerts = $this->alerts($locations, $totals);
        $active = $locations->where('is_active', true)->count();

        return [
            'total' => $locations->count(),
            'active' => $active,
            'inactive' => $locations->count() - $active,
            'assignments' => StorageAssignment::count(),
            'stocked_locations' => $totals->count(),
            'unassigned_items' => InventoryItem::withUnassignedStock()->count(),
            'alerts' => $alerts->pluck('location.id')->unique()->count(),
            'capacity_alerts' => $alerts->where('kind', 'capacity')->count(),
            'temperature_alerts' => $alerts->where('kind', 'temperature')->count(),
            'inactive_stock_alerts' => $alerts->where('kind', 'inactive_stock')->count(),
        ];
    }

    // Safety check: items whose assignments add up to more than their stock.
    // StorageAllocation and Module 1 prevent this, so the list should stay empty.
    public function overAssignedItems(): Collection
    {
        return InventoryItem::query()
            ->withAssignedQuantity()
            ->whereRaw('quantity < (select coalesce(sum(storage_assignments.quantity), 0) from storage_assignments where storage_assignments.inventory_item_id = inventory_items.id)')
            ->orderBy('item_name')
            ->get();
    }

    // Safety check: assignments that break the storage rules (a quantity of
    // zero or less, or part of a piece for items counted in pieces).
    // StorageAllocation refuses these, so like over-assigned items they can
    // only come from outside the application, e.g. a direct database edit.
    public function invalidAssignments(): Collection
    {
        return StorageAssignment::query()
            ->select('storage_assignments.*')
            ->join('inventory_items', 'inventory_items.id', '=', 'storage_assignments.inventory_item_id')
            ->where(fn ($query) => $query
                ->where('storage_assignments.quantity', '<=', 0)
                ->orWhere(fn ($query) => $query
                    ->where('inventory_items.unit', 'pcs')
                    ->whereRaw('storage_assignments.quantity <> FLOOR(storage_assignments.quantity)')))
            ->with(['inventoryItem:id,item_name,unit', 'storageLocation:id,name'])
            ->orderBy('storage_assignments.id')
            ->get();
    }

    /**
     * State check of storage against Module 1, whose stock is authoritative.
     * Used by the monitoring page, `php artisan storage:check-consistency`
     * and after a restore. Each problem is fixed with Correct Assignment,
     * which records the correction in the movement history.
     *
     * @return array{over_assigned: Collection, invalid_assignments: Collection}
     */
    public function consistency(): array
    {
        return [
            'over_assigned' => $this->overAssignedItems(),
            'invalid_assignments' => $this->invalidAssignments(),
        ];
    }
}
