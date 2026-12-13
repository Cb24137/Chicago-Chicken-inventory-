@extends('layouts.app')

@section('title', 'Storage Monitoring')

@section('content')
    <x-page-header
        eyebrow="Food Storage & Inventory Location"
        title="Storage Monitoring"
        description="Capacity usage, manually recorded temperatures and storage alerts, calculated from the database." />

    @include('storage._tabs')

    {{-- ========== ALERTS ========== --}}
    <section class="ccc-card ccc-card-clip ccc-mb" aria-labelledby="alerts-title">
        <div class="ccc-card-header">
            <div>
                <h2 id="alerts-title" class="ccc-card-title"><x-icon name="alert" /> Storage alerts</h2>
                <p class="ccc-card-subtitle">Capacity at or above {{ $warningPercent }}%, latest temperature outside limits, or inactive locations still holding stock</p>
            </div>
            <span class="ccc-badge {{ $alerts->isEmpty() ? 'is-success' : 'is-danger' }}">{{ $alerts->count() }} {{ \Illuminate\Support\Str::plural('alert', $alerts->count()) }}</span>
        </div>

        @if ($alerts->isEmpty() && $overAssigned->isEmpty() && $invalidAssignments->isEmpty())
            <x-empty-state icon="check-circle" title="No storage issues" compact>
                Every location is within its capacity and temperature limits.
            </x-empty-state>
        @else
            <ul class="ccc-row-list">
                @foreach ($alerts as $alert)
                    <li>
                        <div class="ccc-row-main">
                            <span class="ccc-cell-title">{{ $alert['message'] }}</span>
                        </div>
                        <div class="ccc-row-side">
                            <span class="ccc-badge {{ $alert['severity'] === 'critical' ? 'is-danger' : 'is-warning' }}">
                                {{ ['capacity' => 'Capacity', 'temperature' => 'Temperature', 'inactive_stock' => 'Inactive with stock'][$alert['kind']] }}
                            </span>
                            <a href="{{ route('storage-locations.show', $alert['location']) }}" class="ccc-btn ccc-btn-secondary ccc-btn-sm">
                                <x-icon name="eye" /> View
                            </a>
                        </div>
                    </li>
                @endforeach
                @foreach ($overAssigned as $item)
                    <li>
                        <div class="ccc-row-main">
                            <span class="ccc-cell-title">
                                {{ $item->item_name }}: {{ \App\Models\StorageAssignment::formatQuantity($item->assignedQuantity(), $item->unit) }} is assigned to storage but only
                                {{ \App\Models\StorageAssignment::formatQuantity($item->quantity, $item->unit) }} is in stock. Correct the storage quantities.
                            </span>
                        </div>
                        <div class="ccc-row-side">
                            <span class="ccc-badge is-danger">Over-assigned</span>
                            <a href="{{ route('inventory.show', $item->id) }}" class="ccc-btn ccc-btn-secondary ccc-btn-sm"><x-icon name="eye" /> View</a>
                        </div>
                    </li>
                @endforeach
                @foreach ($invalidAssignments as $assignment)
                    <li>
                        <div class="ccc-row-main">
                            <span class="ccc-cell-title">
                                {{ $assignment->inventoryItem->item_name }} in {{ $assignment->storageLocation->name }}: the recorded quantity
                                {{ \App\Models\StorageAssignment::formatQuantity($assignment->quantity, $assignment->inventoryItem->unit) }} is not valid. Correct it after a physical count.
                            </span>
                        </div>
                        <div class="ccc-row-side">
                            <span class="ccc-badge is-danger">Invalid quantity</span>
                            <a href="{{ route('storage.assignments.edit', $assignment) }}" class="ccc-btn ccc-btn-secondary ccc-btn-sm"><x-icon name="edit" /> Correct</a>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <div class="ccc-grid-2 is-even ccc-mb">
        {{-- ========== CAPACITY ========== --}}
        <section class="ccc-card ccc-card-clip" aria-labelledby="capacity-title">
            <div class="ccc-card-header">
                <div>
                    <h2 id="capacity-title" class="ccc-card-title"><x-icon name="chart" /> Capacity usage</h2>
                    <p class="ccc-card-subtitle">Only locations with a recorded capacity · units are never mixed</p>
                </div>
            </div>

            @if ($capacityRows->isEmpty())
                <x-empty-state icon="chart" title="No capacities recorded" compact>
                    Add a capacity (for example 100 kg) when editing a location to see how full it is.
                </x-empty-state>
            @else
                <ul class="ccc-row-list">
                    @foreach ($capacityRows as $row)
                        <li>
                            <div class="ccc-row-main">
                                <a href="{{ route('storage-locations.show', $row['location']) }}" class="ccc-cell-title">{{ $row['location']->name }}</a>
                                <span class="ccc-cell-sub">{{ $row['location']->type }} · capacity {{ $row['location']->capacityLabel() }}</span>
                            </div>
                            <div class="ccc-row-side" style="flex: 1 1 200px;">
                                @include('storage._capacity', ['usage' => $row['usage']])
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($withoutCapacity)
                <p class="ccc-manual-note" style="padding: 0 20px 16px;">
                    <x-icon name="info" />
                    <span>{{ $withoutCapacity }} {{ \Illuminate\Support\Str::plural('location', $withoutCapacity) }} {{ $withoutCapacity === 1 ? 'has' : 'have' }} no capacity recorded, so usage is not calculated for {{ $withoutCapacity === 1 ? 'it' : 'them' }}.</span>
                </p>
            @endif
        </section>

        {{-- ========== CURRENT TEMPERATURES ========== --}}
        <section class="ccc-card ccc-card-clip" aria-labelledby="temperature-title">
            <div class="ccc-card-header">
                <div>
                    <h2 id="temperature-title" class="ccc-card-title"><x-icon name="clock" /> Latest temperatures</h2>
                    <p class="ccc-card-subtitle">{{ implode(' and ', \App\Models\StorageLocation::temperatureTypes()) }} locations · manual readings</p>
                </div>
            </div>

            @if ($temperatureLocations->isEmpty())
                <x-empty-state icon="clock" title="No chilled or frozen locations" compact>
                    Add a freezer or refrigerator to record temperatures.
                </x-empty-state>
            @else
                <ul class="ccc-row-list">
                    @foreach ($temperatureLocations as $location)
                        @php $reading = $location->latestTemperatureReading; @endphp
                        <li>
                            <div class="ccc-row-main">
                                <a href="{{ route('storage-locations.show', $location) }}" class="ccc-cell-title">{{ $location->name }}</a>
                                <span class="ccc-cell-sub">
                                    Safe range {{ $location->temperatureLimitsLabel() }}{{ $location->is_active ? '' : ' · inactive' }}
                                </span>
                            </div>
                            <div class="ccc-row-side">
                                @if ($reading)
                                    <span class="ccc-temp {{ $reading->isWarning() ? 'is-warning' : '' }}" title="Recorded {{ $reading->recorded_at->format('d M Y, g:i A') }}{{ $reading->user ? ' by ' . $reading->user->name : '' }}">
                                        {{ $reading->temperatureLabel() }}
                                    </span>
                                    <span class="ccc-badge {{ $reading->isWarning() ? 'is-danger' : ($reading->status === 'within' ? 'is-success' : 'is-neutral') }} ccc-badge-sm">{{ $reading->statusLabel() }}</span>
                                @else
                                    <span class="ccc-muted">No reading yet</span>
                                @endif
                                <a href="{{ route('storage.temperatures.create', $location) }}" class="ccc-btn ccc-btn-soft ccc-btn-sm">
                                    <x-icon name="plus" /> Record
                                </a>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif

            <p class="ccc-manual-note" style="padding: 0 20px 16px;">
                <x-icon name="info" />
                <span>Temperatures are entered by staff from each unit's thermometer. The system is not connected to sensors, so readings are only as current as the last manual entry.</span>
            </p>
        </section>
    </div>

    {{-- ========== TEMPERATURE RECORDS ========== --}}
    <section id="temperature-records" class="ccc-card ccc-card-clip" aria-labelledby="records-title">
        <div class="ccc-card-header">
            <div>
                <h2 id="records-title" class="ccc-card-title"><x-icon name="file" /> Temperature records</h2>
                <p class="ccc-card-subtitle">Manually recorded readings, newest first, with the limits that applied at the time</p>
            </div>
        </div>

        <form method="GET" action="{{ route('storage.monitoring.index') }}#temperature-records" class="ccc-filters">
            <div class="ccc-field">
                <label for="location" class="ccc-label">Location</label>
                <select id="location" name="location" class="ccc-input">
                    <option value="">All locations</option>
                    @foreach ($temperatureLocations as $location)
                        <option value="{{ $location->id }}" @selected($readingLocationId === $location->id)>{{ $location->name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="ccc-field">
                <label for="readings" class="ccc-label">Readings</label>
                <select id="readings" name="readings" class="ccc-input">
                    <option value="">All readings</option>
                    <option value="warnings" @selected($warningsOnly)>Outside limits only</option>
                </select>
            </div>

            <div class="ccc-filter-actions">
                <button type="submit" class="ccc-btn ccc-btn-primary"><x-icon name="filter" /> Filter</button>
                @if ($readingLocationId || $warningsOnly)
                    <a href="{{ route('storage.monitoring.index') }}#temperature-records" class="ccc-btn ccc-btn-secondary">Reset</a>
                @endif
            </div>
        </form>

        @if ($readings->isEmpty())
            <x-empty-state icon="clock" title="No temperature records" compact>
                Use Record on a freezer or refrigerator to add the first reading.
            </x-empty-state>
        @else
            <div class="ccc-table-wrap">
                <table class="ccc-table is-compact">
                    <thead>
                        <tr>
                            <th scope="col">Reading time</th>
                            <th scope="col">Location</th>
                            <th scope="col" class="is-num">Temperature</th>
                            <th scope="col">Limits at the time</th>
                            <th scope="col">Status</th>
                            <th scope="col">Recorded by</th>
                            <th scope="col">Notes</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($readings as $reading)
                            <tr>
                                <td class="ccc-nowrap">{{ $reading->recorded_at->format('d M Y, g:i A') }}</td>
                                <td><a href="{{ route('storage-locations.show', $reading->storage_location_id) }}" class="ccc-text-link">{{ $reading->storageLocation->name }}</a></td>
                                <td class="is-num"><span class="ccc-temp {{ $reading->isWarning() ? 'is-warning' : '' }}">{{ $reading->temperatureLabel() }}</span></td>
                                <td>{{ $reading->limitsLabel() }}</td>
                                <td>
                                    <span class="ccc-badge {{ $reading->isWarning() ? 'is-danger' : ($reading->status === 'within' ? 'is-success' : 'is-neutral') }} ccc-badge-sm">{{ $reading->statusLabel() }}</span>
                                </td>
                                <td>{{ $reading->user?->name ?? 'Unknown user' }}</td>
                                <td class="ccc-cell-wrap">{{ $reading->notes ?: '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{ $readings->fragment('temperature-records')->links() }}
        @endif
    </section>
@endsection
