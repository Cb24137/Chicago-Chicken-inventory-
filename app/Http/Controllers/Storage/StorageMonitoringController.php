<?php

namespace App\Http\Controllers\Storage;

use App\Http\Controllers\Controller;
use App\Http\Requests\Storage\TemperatureReadingRequest;
use App\Models\ActivityLog;
use App\Models\StorageLocation;
use App\Models\StorageTemperatureReading;
use App\Services\AlertService;
use App\Services\Storage\StorageMonitor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Module 3: capacity usage, manual temperature records and storage alerts.
// Temperatures are typed in by staff; no sensors are connected.
class StorageMonitoringController extends Controller
{
    public function __construct(private StorageMonitor $monitor)
    {
    }

    public function index(Request $request)
    {
        $locations = StorageLocation::with('latestTemperatureReading.user:id,name')->orderBy('name')->get();
        $totals = $this->monitor->unitTotals();

        $readingLocationId = $request->integer('location') ?: null;
        $warningsOnly = $request->input('readings') === 'warnings';

        $readings = StorageTemperatureReading::query()
            ->with(['storageLocation:id,name', 'user:id,name'])
            ->when($readingLocationId, fn ($query, $id) => $query->where('storage_location_id', $id))
            ->when($warningsOnly, fn ($query) => $query->whereIn('status', ['above', 'below']))
            ->latest('recorded_at')
            ->latest('id')
            ->paginate(config('storage.history_per_page', 15))
            ->withQueryString();

        return view('storage.monitoring.index', [
            'alerts' => $this->monitor->alerts($locations, $totals),
            'overAssigned' => $this->monitor->overAssignedItems(),
            'invalidAssignments' => $this->monitor->invalidAssignments(),
            'capacityRows' => $locations->filter->hasCapacity()->map(fn (StorageLocation $location) => [
                'location' => $location,
                'usage' => $this->monitor->capacity($location, $totals->get($location->id)['units'] ?? []),
            ])->values(),
            'withoutCapacity' => $locations->reject->hasCapacity()->count(),
            'temperatureLocations' => $locations->filter->isTemperatureMonitored()->values(),
            'readings' => $readings,
            'readingLocationId' => $readingLocationId,
            'warningsOnly' => $warningsOnly,
            'warningPercent' => $this->monitor->warningPercent(),
        ]);
    }

    // Record Temperature form
    public function createReading(Request $request, StorageLocation $storageLocation)
    {
        if (! $storageLocation->isTemperatureMonitored()) {
            return redirect()->route('storage-locations.show', $storageLocation)
                ->with('error', "{$storageLocation->type} locations do not use temperature records.");
        }

        return view('storage.monitoring.create-reading', [
            'location' => $storageLocation->load('latestTemperatureReading'),
            'returnTo' => $request->input('return') === 'location' ? 'location' : 'monitoring',
        ]);
    }

    public function storeReading(TemperatureReadingRequest $request, StorageLocation $storageLocation, AlertService $alerts)
    {
        if (! $storageLocation->isTemperatureMonitored()) {
            return redirect()->route('storage-locations.show', $storageLocation)
                ->with('error', "{$storageLocation->type} locations do not use temperature records.");
        }

        $temperature = (float) $request->input('temperature');

        // The reading, its warning notifications and its history entry are
        // saved together: a failure part-way leaves none of them behind
        $reading = DB::transaction(function () use ($request, $storageLocation, $temperature, $alerts) {
            // The current limits are copied onto the reading as a record of what applied
            $reading = $storageLocation->temperatureReadings()->create([
                'temperature' => $temperature,
                'recorded_at' => $request->date('recorded_at', 'Y-m-d\TH:i'),
                'min_limit' => $storageLocation->min_temperature,
                'max_limit' => $storageLocation->max_temperature,
                'status' => $storageLocation->temperatureStatus($temperature),
                'notes' => $request->input('notes'),
                'user_id' => $request->user()->id,
            ]);

            $summary = "Recorded {$reading->temperatureLabel()} at {$storageLocation->name}";

            if ($reading->isWarning()) {
                $summary .= " – {$reading->statusLabel()} ({$storageLocation->temperatureLimitsLabel()})";
                $alerts->temperatureOutOfRange($reading);
            }

            ActivityLog::record('storage', 'temperature', $reading, $summary . ' (manual reading)');

            return $reading;
        });

        $redirect = $request->input('return') === 'location'
            ? redirect()->route('storage-locations.show', $storageLocation)
            : redirect()->route('storage.monitoring.index');

        return $reading->isWarning()
            ? $redirect->with('warning', "Temperature recorded. Warning: {$reading->temperatureLabel()} is " . strtolower($reading->statusLabel())
                . " for {$storageLocation->name} (safe range {$storageLocation->temperatureLimitsLabel()}). Check the unit and move stock if needed.")
            : $redirect->with('success', "Temperature recorded: {$reading->temperatureLabel()} at {$storageLocation->name}"
                . ($reading->status === 'within' ? ', within the safe range.' : '. Set temperature limits on the location to get warnings.'));
    }
}
