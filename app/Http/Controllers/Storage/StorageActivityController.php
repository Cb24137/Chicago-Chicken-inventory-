<?php

namespace App\Http\Controllers\Storage;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\StorageTemperatureReading;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\Request;

// Module 3: storage activity history, read from the shared activity log.
// Movement entries link to their storage_movements row for the item,
// quantity and locations.
class StorageActivityController extends Controller
{
    // Activity log action => filter label
    public const ACTIONS = [
        'assigned' => 'Inventory assigned',
        'transferred' => 'Inventory transferred',
        'corrected' => 'Quantity corrected',
        'removed' => 'Removed from location',
        'temperature' => 'Temperature recorded',
        'created' => 'Location added',
        'updated' => 'Location updated',
        'activated' => 'Location activated',
        'deactivated' => 'Location deactivated',
        'legacy_cleared' => 'Legacy count cleared',
        'deleted' => 'Location deleted',
    ];

    public function index(Request $request)
    {
        $action = $request->query('action');
        $action = is_string($action) && array_key_exists($action, self::ACTIONS) ? $action : null;

        $activities = ActivityLog::query()
            ->where('module', 'storage')
            ->when($action, fn ($query, $action) => $query->where('action', $action))
            // One query per record type, plus the reading locations (no N+1)
            ->with(['user:id,name', 'subject' => fn (MorphTo $morphTo) => $morphTo->morphWith([
                StorageTemperatureReading::class => ['storageLocation:id,name'],
            ])])
            ->latest('id')
            ->paginate(config('storage.history_per_page', 15))
            ->withQueryString();

        return view('storage.activity.index', compact('activities', 'action'));
    }
}
