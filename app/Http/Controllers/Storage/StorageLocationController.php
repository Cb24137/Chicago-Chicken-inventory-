<?php

namespace App\Http\Controllers\Storage;

use App\Http\Controllers\Controller;
use App\Http\Requests\Storage\StorageLocationRequest;
use App\Models\ActivityLog;
use App\Models\InventoryItem;
use App\Models\StorageLocation;
use App\Models\StorageMovement;
use App\Services\Storage\StorageMonitor;
use App\Support\Quiet;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

// Module 3: storage locations (overview, view details and CRUD)
class StorageLocationController extends Controller
{
    // Overview filters: value => label
    public const STOCK_FILTERS = [
        'with' => 'With assigned inventory',
        'without' => 'Without assigned inventory',
        'legacy' => 'Legacy count only (no products yet)',
    ];
    public const CAPACITY_FILTERS = ['warning' => 'Near or over capacity', 'not_set' => 'Capacity not set'];

    public function __construct(private StorageMonitor $monitor)
    {
    }

    // READ: summary cards, search and filters, locations table
    public function index(Request $request)
    {
        $filters = $this->filters($request);

        $locations = StorageLocation::query()
            ->when($filters['search'] !== '', fn ($query) => $query->where('name', 'like', "%{$filters['search']}%"))
            ->when($filters['type'], fn ($query, $type) => $query->where('type', $type))
            ->when($filters['status'], fn ($query, $status) => $query->where('is_active', $status === 'active'))
            ->when($filters['stock'] === 'with', fn ($query) => $query->has('assignments'))
            ->when($filters['stock'] === 'without', fn ($query) => $query->doesntHave('assignments'))
            // Still waiting for their real products to be assigned
            ->when($filters['stock'] === 'legacy', fn ($query) => $query->doesntHave('assignments')->where('quantity', '>', 0))
            ->when($filters['capacity'] === 'warning', fn ($query) => $query->whereKey($this->monitor->capacityWarningLocationIds()))
            ->when($filters['capacity'] === 'not_set', fn ($query) => $query->where(fn ($query) => $query->whereNull('capacity')->orWhereNull('capacity_unit')))
            ->latest()
            ->paginate(config('storage.per_page', 10))
            ->withQueryString();

        // Stored quantities and capacity for the rows on this page only
        $totals = $this->monitor->unitTotals($locations->getCollection()->modelKeys());
        $usages = $locations->getCollection()->mapWithKeys(fn (StorageLocation $location) => [
            $location->id => $this->monitor->capacity($location, $totals->get($location->id)['units'] ?? []),
        ]);

        return view('storage.locations.index', $filters + [
            'locations' => $locations,
            'totals' => $totals,
            'usages' => $usages,
            // Totals for all locations, whatever the filters
            'summary' => $this->monitor->summary(),
            'legacyCount' => StorageLocation::where('quantity', '>', 0)->count(),
        ]);
    }

    // CREATE FORM
    public function create()
    {
        return view('storage.locations.create');
    }

    // STORE
    public function store(StorageLocationRequest $request)
    {
        StorageLocation::create($request->locationData());

        return redirect()
            ->route('storage-locations.index')
            ->with('success', 'Storage location created successfully.');
    }

    // VIEW DETAILS (read-only): assigned inventory, capacity, conditions and recent activity
    public function show(StorageLocation $storageLocation)
    {
        $assignments = $storageLocation->assignments()
            ->with('inventoryItem')
            ->orderBy(InventoryItem::select('item_name')->whereColumn('inventory_items.id', 'storage_assignments.inventory_item_id'))
            ->get()
            // The row actions name the location; reuse it instead of querying it again per row
            ->each->setRelation('storageLocation', $storageLocation);

        $units = $this->monitor->unitTotals([$storageLocation->id])->get($storageLocation->id)['units'] ?? [];

        return view('storage.locations.show', [
            'storageLocation' => $storageLocation,
            'assignments' => $assignments,
            'units' => $units,
            'capacity' => $this->monitor->capacity($storageLocation, $units),
            'readings' => $storageLocation->temperatureReadings()->with('user')->latest('recorded_at')->latest('id')->take(5)->get(),
            'movements' => StorageMovement::forLocation($storageLocation->id)->with('user')->latest('id')->take(5)->get(),
        ]);
    }

    // EDIT FORM
    public function edit(StorageLocation $storageLocation)
    {
        return view('storage.locations.edit', compact('storageLocation'));
    }

    // UPDATE
    public function update(StorageLocationRequest $request, StorageLocation $storageLocation)
    {
        $storageLocation->update($request->locationData());

        return redirect()
            ->route('storage-locations.index')
            ->with('success', 'Storage location updated successfully.');
    }

    // DELETE (only empty locations without history that must be kept)
    public function destroy(StorageLocation $storageLocation)
    {
        if ($storageLocation->assignments()->exists()) {
            return back()->withErrors([
                'location' => "Cannot delete {$storageLocation->name} because inventory is assigned to it. Transfer its stock to another location first.",
            ]);
        }

        if ($storageLocation->temperatureReadings()->exists()) {
            return back()->withErrors([
                'location' => "{$storageLocation->name} has temperature records, which are kept as food safety history. Deactivate the location instead of deleting it.",
            ]);
        }

        try {
            $storageLocation->delete();
        } catch (QueryException) {
            return back()->withErrors([
                'location' => 'This location is referenced by other records.',
            ]);
        }

        return redirect()
            ->route('storage-locations.index')
            ->with('success', 'Storage location deleted successfully.');
    }

    // Safe transition: retire the legacy item count once real products are
    // assigned. Before that, the old figure is kept (edit the location to
    // correct it by hand).
    public function clearLegacyCount(StorageLocation $storageLocation)
    {
        if (! $storageLocation->quantity) {
            return back()->with('error', "{$storageLocation->name} has no legacy item count to clear.");
        }

        if (! $storageLocation->assignments()->exists()) {
            return back()->with('error', "Assign the real products kept in {$storageLocation->name} before clearing its legacy count, so the old figure is not lost first.");
        }

        $previous = $storageLocation->quantity;

        // One clear history entry instead of the generic "updated: quantity"
        Quiet::run(fn () => $storageLocation->update(['quantity' => null]));
        ActivityLog::record('storage', 'legacy_cleared', $storageLocation,
            "Cleared the legacy item count ({$previous} items) of storage location “{$storageLocation->name}” after real products were assigned");

        return back()->with('success', "Legacy count cleared. {$storageLocation->name} now shows only its real assigned products.");
    }

    // Only accept known filter values
    private function filters(Request $request): array
    {
        $pick = fn (string $key, array $allowed) => in_array($request->input($key), $allowed, true) ? $request->input($key) : null;

        return [
            'search' => trim((string) $request->input('search')),
            'type' => $pick('type', StorageLocation::types()),
            'status' => $pick('status', ['active', 'inactive']),
            'stock' => $pick('stock', array_keys(self::STOCK_FILTERS)),
            'capacity' => $pick('capacity', array_keys(self::CAPACITY_FILTERS)),
        ];
    }
}
