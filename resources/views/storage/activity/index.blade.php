@extends('layouts.app')

@section('title', 'Storage Activity History')

@section('content')
    @php
        $badgeTone = [
            'assigned' => 'is-success', 'transferred' => 'is-info', 'corrected' => 'is-warning', 'removed' => 'is-warning',
            'temperature' => 'is-brand', 'deactivated' => 'is-neutral', 'deleted' => 'is-danger',
        ];
    @endphp

    <x-page-header
        eyebrow="Food Storage & Inventory Location"
        title="Storage Activity History"
        description="Every storage action and the person who made it: assignments, transfers, corrections, temperature records and location changes." />

    @include('storage._tabs')

    <section class="ccc-card ccc-card-clip" aria-labelledby="activity-title">
        <div class="ccc-card-header">
            <div>
                <h2 id="activity-title" class="ccc-card-title"><x-icon name="activity" /> Activity history</h2>
                <p class="ccc-card-subtitle">Newest first · from the shared activity log</p>
            </div>
        </div>

        <form method="GET" action="{{ route('storage.activity.index') }}" class="ccc-filters">
            <div class="ccc-field">
                <label for="action" class="ccc-label">Action</label>
                <select id="action" name="action" class="ccc-input">
                    <option value="">All actions</option>
                    @foreach (\App\Http\Controllers\Storage\StorageActivityController::ACTIONS as $value => $label)
                        <option value="{{ $value }}" @selected($action === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div class="ccc-filter-actions">
                <button type="submit" class="ccc-btn ccc-btn-primary"><x-icon name="filter" /> Filter</button>
                @if ($action)
                    <a href="{{ route('storage.activity.index') }}" class="ccc-btn ccc-btn-secondary">Reset</a>
                @endif
            </div>
        </form>

        @if ($activities->isEmpty())
            <x-empty-state icon="activity" :title="$action ? 'No matching activity' : 'No storage activity yet'">
                {{ $action ? 'Try another action type.' : 'Adding locations, assigning or transferring stock and recording temperatures will be listed here.' }}
            </x-empty-state>
        @else
            <div class="ccc-table-wrap">
                <table class="ccc-table is-compact">
                    <thead>
                        <tr>
                            <th scope="col">Date &amp; time</th>
                            <th scope="col">Action</th>
                            <th scope="col">Inventory item</th>
                            <th scope="col" class="is-num">Quantity</th>
                            <th scope="col">From</th>
                            <th scope="col">To / location</th>
                            <th scope="col">Details</th>
                            <th scope="col">User</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($activities as $activity)
                            @php
                                $subject = $activity->subject;
                                $movement = $subject instanceof \App\Models\StorageMovement ? $subject : null;
                                $reading = $subject instanceof \App\Models\StorageTemperatureReading ? $subject : null;
                                $location = $subject instanceof \App\Models\StorageLocation ? $subject : null;
                            @endphp
                            <tr>
                                <td class="ccc-nowrap">{{ $activity->created_at->format('d M Y, g:i A') }}</td>
                                <td>
                                    <span class="ccc-badge {{ $badgeTone[$activity->action] ?? 'is-neutral' }} ccc-badge-sm">
                                        {{ \App\Http\Controllers\Storage\StorageActivityController::ACTIONS[$activity->action] ?? ucfirst($activity->action) }}
                                    </span>
                                </td>
                                <td>
                                    @if ($movement)
                                        {{ $movement->item_name }}
                                    @else
                                        <span class="ccc-muted">—</span>
                                    @endif
                                </td>
                                <td class="is-num">
                                    @if ($movement)
                                        <strong>{{ $movement->changeLabel() }}</strong>
                                    @elseif ($reading)
                                        <span class="ccc-temp {{ $reading->isWarning() ? 'is-warning' : '' }}">{{ $reading->temperatureLabel() }}</span>
                                    @else
                                        <span class="ccc-muted">—</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($movement)
                                        @include('storage._location-link', ['id' => $movement->from_location_id, 'name' => $movement->from_location_name])
                                    @else
                                        <span class="ccc-muted">—</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($movement)
                                        @include('storage._location-link', ['id' => $movement->to_location_id, 'name' => $movement->to_location_name])
                                    @elseif ($reading)
                                        @include('storage._location-link', ['id' => $reading->storage_location_id, 'name' => $reading->storageLocation?->name])
                                    @elseif ($location)
                                        @include('storage._location-link', ['id' => $location->id, 'name' => $location->name])
                                    @else
                                        <span class="ccc-muted">—</span>
                                    @endif
                                </td>
                                <td class="ccc-cell-wrap">{{ $activity->description }}</td>
                                <td>{{ $activity->user?->name ?? 'Unknown user' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{ $activities->links() }}
        @endif
    </section>
@endsection
