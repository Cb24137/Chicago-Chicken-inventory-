@extends('layouts.app')

@section('title', $storageLocation->name)

@section('content')
    @php
        $qty = fn ($value, $unit) => \App\Models\StorageAssignment::formatQuantity($value, $unit);
        $monitored = $storageLocation->isTemperatureMonitored();
        $latestReading = $readings->first();
    @endphp

    <x-page-header
        eyebrow="Storage Locations"
        :title="$storageLocation->name"
        :description="$storageLocation->type . ' storage location.'"
        :back="route('storage-locations.index')"
        back-label="Back to storage locations">
        <x-slot:actions>
            @if ($storageLocation->is_active)
                <a href="{{ route('storage.assignments.create', ['storage_location_id' => $storageLocation->id]) }}" class="ccc-btn ccc-btn-primary">
                    <x-icon name="plus" /> Assign Inventory
                </a>
            @endif
            @if ($assignments->isNotEmpty())
                <a href="{{ route('storage.transfers.create', ['from_location_id' => $storageLocation->id]) }}" class="ccc-btn ccc-btn-secondary">
                    <x-icon name="arrow-right" /> Transfer Inventory
                </a>
            @endif
            @if ($monitored)
                <a href="{{ route('storage.temperatures.create', [$storageLocation, 'return' => 'location']) }}" class="ccc-btn ccc-btn-secondary">
                    <x-icon name="clock" /> Record Temperature
                </a>
            @endif
            @can('manage-storage')
                <a href="{{ route('storage-locations.edit', $storageLocation) }}" class="ccc-btn ccc-btn-soft">
                    <x-icon name="edit" /> Edit Location
                </a>
            @endcan
        </x-slot:actions>
    </x-page-header>

    @include('storage._tabs')

    {{-- Safe transition from the old item count to real linked products --}}
    @if ($storageLocation->quantity)
        <div class="ccc-alert is-info" role="note">
            <x-icon name="info" />
            <div class="ccc-alert-content">
                @if ($assignments->isEmpty())
                    <strong>Legacy count only.</strong>
                    This location shows {{ number_format($storageLocation->quantity) }} {{ \Illuminate\Support\Str::plural('item', $storageLocation->quantity) }} from before inventory assignments existed,
                    but no real products are linked to it yet.
                    {{ $storageLocation->is_active ? 'Use Assign Inventory to record the actual products kept here.' : 'The location is inactive, so products cannot be assigned to it.' }}
                @else
                    <strong>Real products are now assigned.</strong>
                    The legacy count ({{ number_format($storageLocation->quantity) }} {{ \Illuminate\Support\Str::plural('item', $storageLocation->quantity) }}) is no longer needed and can be cleared.
                @endif
            </div>
            @if ($assignments->isNotEmpty())
                <form method="POST" action="{{ route('storage-locations.legacy.clear', $storageLocation) }}" class="ccc-inline-form"
                      data-confirm="Clear the legacy count of {{ number_format($storageLocation->quantity) }} items? The real assigned products are not affected.">
                    @csrf
                    @method('PATCH')
                    <button type="submit" class="ccc-btn ccc-btn-secondary ccc-btn-sm">
                        <x-icon name="check" /> Clear Legacy Count
                    </button>
                </form>
            @endif
        </div>
    @endif

    <div class="ccc-grid-2 ccc-mb">
        <section class="ccc-card" aria-labelledby="storage-details-title">
            <div class="ccc-card-header" style="padding-bottom: 14px;">
                <h2 id="storage-details-title" class="ccc-card-title"><x-icon name="storage" /> Location details</h2>
                @if ($storageLocation->is_active)
                    <span class="ccc-badge is-success"><x-icon name="check-circle" /> Active</span>
                @else
                    <span class="ccc-badge is-neutral"><x-icon name="close" /> Inactive</span>
                @endif
            </div>

            <dl class="ccc-details">
                <div>
                    <dt>Location name</dt>
                    <dd>{{ $storageLocation->name }}</dd>
                </div>
                <div>
                    <dt>Storage type</dt>
                    <dd>{{ $storageLocation->type }}</dd>
                </div>
                <div>
                    <dt>Recorded quantity (legacy count)</dt>
                    <dd>
                        {{ $storageLocation->quantity !== null ? number_format($storageLocation->quantity) . ' ' . \Illuminate\Support\Str::plural('item', $storageLocation->quantity) : '—' }}
                        @if ($storageLocation->quantity)
                            <span class="ccc-cell-sub">Entered before assignments existed. No unit and not linked to stock.</span>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt>Status</dt>
                    <dd>{{ $storageLocation->is_active ? 'Active · in use' : 'Inactive · not in use' }}</dd>
                </div>
                <div class="is-full">
                    <dt>Description</dt>
                    <dd class="is-plain">{{ $storageLocation->description ?: 'No description added.' }}</dd>
                </div>
                <div>
                    <dt>Capacity</dt>
                    <dd>{{ $storageLocation->capacityLabel() }}</dd>
                </div>
                <div>
                    <dt>Temperature limits</dt>
                    <dd>{{ $monitored ? $storageLocation->temperatureLimitsLabel() : 'Not monitored for this type' }}</dd>
                </div>
                <div>
                    <dt>Added on</dt>
                    <dd>{{ $storageLocation->created_at?->format('d M Y') ?? '—' }}</dd>
                </div>
                <div>
                    <dt>Last updated</dt>
                    <dd>{{ $storageLocation->updated_at?->format('d M Y, g:i A') ?? '—' }}</dd>
                </div>
            </dl>
        </section>

        <div class="ccc-stack">
            {{-- Capacity: only measured when every item uses the capacity unit --}}
            <section class="ccc-card" aria-labelledby="storage-capacity-title">
                <div class="ccc-card-header">
                    <h2 id="storage-capacity-title" class="ccc-card-title"><x-icon name="chart" /> Capacity</h2>
                    @if ($capacity->needsAttention())
                        <span class="ccc-badge is-{{ $capacity->status === \App\Support\CapacityUsage::OVER ? 'danger' : 'warning' }}">{{ $capacity->statusLabel() }}</span>
                    @endif
                </div>
                <div class="ccc-card-body">
                    @if ($capacity->isMeasurable())
                        @include('storage._capacity', ['usage' => $capacity])
                    @elseif ($capacity->status === \App\Support\CapacityUsage::MIXED)
                        <p class="ccc-capacity-text">
                            Capacity is recorded as <strong>{{ $storageLocation->capacityLabel() }}</strong>, but this location also holds items measured in
                            {{ implode(', ', array_keys($capacity->otherUnits)) }}. Different units cannot be added together, so usage is unavailable.
                        </p>
                    @else
                        <p class="ccc-capacity-text">No capacity recorded. Add one on the Edit Location page to see how full this location is.</p>
                    @endif

                    <p class="ccc-label" style="margin: 14px 0 6px;">Stored by unit</p>
                    @if ($units)
                        <div class="ccc-unit-list">
                            @foreach ($units as $unit => $amount)
                                <span class="ccc-badge is-neutral">{{ $qty($amount, $unit) }}</span>
                            @endforeach
                        </div>
                    @else
                        <p class="ccc-muted">Nothing assigned yet.</p>
                    @endif
                </div>
            </section>

            {{-- Storage conditions: manual readings only --}}
            <section class="ccc-card" aria-labelledby="storage-conditions-title">
                <div class="ccc-card-header">
                    <h2 id="storage-conditions-title" class="ccc-card-title"><x-icon name="clock" /> Storage conditions</h2>
                    @if ($latestReading?->isWarning())
                        <span class="ccc-badge is-danger"><x-icon name="alert" /> {{ $latestReading->statusLabel() }}</span>
                    @endif
                </div>
                <div class="ccc-card-body">
                    @if (! $monitored)
                        <p class="ccc-muted">{{ $storageLocation->type }} locations do not use temperature records.</p>
                    @elseif (! $latestReading)
                        <p class="ccc-muted">No temperature recorded yet.</p>
                    @else
                        <p>
                            Latest reading:
                            <span class="ccc-temp {{ $latestReading->isWarning() ? 'is-warning' : '' }}">{{ $latestReading->temperatureLabel() }}</span>
                            <span class="ccc-cell-sub">{{ $latestReading->recorded_at->format('d M Y, g:i A') }} · {{ $latestReading->statusLabel() }}</span>
                        </p>
                    @endif
                    @if ($monitored)
                        <p class="ccc-manual-note ccc-mt-xs">
                            <x-icon name="info" />
                            <span>Temperatures are recorded by staff by hand. No sensors are connected.</span>
                        </p>
                    @endif
                </div>
            </section>
        </div>
    </div>

    {{-- Assigned inventory items (no editable fields; each action opens its own page) --}}
    <section class="ccc-card ccc-card-clip ccc-mb" aria-labelledby="storage-items-title">
        <div class="ccc-card-header">
            <div>
                <h2 id="storage-items-title" class="ccc-card-title"><x-icon name="inventory" /> Assigned inventory items</h2>
                <p class="ccc-card-subtitle">
                    Products from Food &amp; Beverage Inventory kept in {{ $storageLocation->name }}
                    · {{ $assignments->count() }} {{ \Illuminate\Support\Str::plural('product', $assignments->count()) }}
                </p>
            </div>
        </div>

        @if ($assignments->isEmpty())
            <x-empty-state icon="inventory" title="No inventory assigned" compact>
                @if ($storageLocation->is_active)
                    Use Assign Inventory to record which items are kept here.
                @else
                    This location is inactive, so new stock cannot be assigned to it.
                @endif
            </x-empty-state>
        @else
            <div class="ccc-table-wrap">
                <table class="ccc-table is-compact">
                    <thead>
                        <tr>
                            <th scope="col">Item Name</th>
                            <th scope="col">Category</th>
                            <th scope="col" class="is-num">Quantity</th>
                            <th scope="col">Unit</th>
                            <th scope="col">Date Assigned</th>
                            <th scope="col" class="is-actions">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($assignments as $assignment)
                            <tr>
                                <td>
                                    <a href="{{ route('inventory.show', $assignment->inventory_item_id) }}" class="ccc-cell-title">{{ $assignment->inventoryItem->item_name }}</a>
                                    @if ($assignment->notes)
                                        <span class="ccc-cell-sub">{{ $assignment->notes }}</span>
                                    @endif
                                </td>
                                <td>{{ $assignment->inventoryItem->category }}</td>
                                <td class="is-num"><strong>{{ rtrim(rtrim(number_format((float) $assignment->quantity, 2), '0'), '.') }}</strong></td>
                                <td>{{ $assignment->inventoryItem->unit }}</td>
                                <td>
                                    {{ $assignment->created_at?->format('d M Y') ?? '—' }}
                                    @if ($assignment->updated_at?->gt($assignment->created_at))
                                        <span class="ccc-cell-sub">Updated {{ $assignment->updated_at->format('d M Y, g:i A') }}</span>
                                    @endif
                                </td>
                                <td class="is-actions">
                                    @include('storage._assignment-actions', ['assignment' => $assignment])
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="ccc-items-total">
                            <td colspan="2">Total stored ({{ $assignments->count() }} {{ \Illuminate\Support\Str::plural('product', $assignments->count()) }})</td>
                            <td colspan="4">
                                {{-- One total per unit; kg, litres and pieces are never added together --}}
                                <div class="ccc-unit-list">
                                    @foreach ($units as $unit => $amount)
                                        <span class="ccc-badge is-neutral">{{ $qty($amount, $unit) }}</span>
                                    @endforeach
                                </div>
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @endif
    </section>

    <div class="ccc-grid-2 is-even">
        {{-- Recent movements into and out of this location --}}
        <section class="ccc-card ccc-card-clip" aria-labelledby="storage-movements-title">
            <div class="ccc-card-header">
                <div>
                    <h2 id="storage-movements-title" class="ccc-card-title"><x-icon name="activity" /> Recent inventory movements</h2>
                    <p class="ccc-card-subtitle">Assignments, transfers and corrections</p>
                </div>
                <a href="{{ route('storage.transfers.index', ['location' => $storageLocation->id]) }}" class="ccc-card-link">All transfers</a>
            </div>

            @if ($movements->isEmpty())
                <x-empty-state icon="activity" title="No movements yet" compact>
                    Stock assigned to, transferred from or corrected at this location will be listed here.
                </x-empty-state>
            @else
                <ul class="ccc-row-list">
                    @foreach ($movements as $movement)
                        <li>
                            <div class="ccc-row-main">
                                <span class="ccc-cell-title">{{ $movement->summary() }}</span>
                                <span class="ccc-cell-sub">
                                    {{ $movement->created_at->format('d M Y, g:i A') }} · {{ $movement->user?->name ?? 'Unknown user' }}
                                    @if ($movement->reason) · {{ $movement->reason }} @endif
                                </span>
                            </div>
                            <span class="ccc-badge is-neutral">{{ $movement->typeLabel() }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        {{-- Recent temperature readings --}}
        <section class="ccc-card ccc-card-clip" aria-labelledby="storage-readings-title">
            <div class="ccc-card-header">
                <div>
                    <h2 id="storage-readings-title" class="ccc-card-title"><x-icon name="clock" /> Recent temperature records</h2>
                    <p class="ccc-card-subtitle">Manual readings · safe range {{ $monitored ? $storageLocation->temperatureLimitsLabel() : 'not applicable' }}</p>
                </div>
                @if ($monitored)
                    <a href="{{ route('storage.monitoring.index', ['location' => $storageLocation->id]) }}" class="ccc-card-link">All readings</a>
                @endif
            </div>

            @if ($readings->isEmpty())
                <x-empty-state icon="clock" title="{{ $monitored ? 'No readings yet' : 'Not monitored' }}" compact>
                    {{ $monitored ? 'Use Record Temperature to log the thermometer reading.' : 'Temperature records are only kept for chilled and frozen storage.' }}
                </x-empty-state>
            @else
                <ul class="ccc-row-list">
                    @foreach ($readings as $reading)
                        <li>
                            <div class="ccc-row-main">
                                <span class="ccc-temp {{ $reading->isWarning() ? 'is-warning' : '' }}">{{ $reading->temperatureLabel() }}</span>
                                <span class="ccc-cell-sub">{{ $reading->recorded_at->format('d M Y, g:i A') }} · {{ $reading->user?->name ?? 'Unknown user' }}</span>
                            </div>
                            <span class="ccc-badge {{ $reading->isWarning() ? 'is-danger' : ($reading->status === 'within' ? 'is-success' : 'is-neutral') }}">{{ $reading->statusLabel() }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>
@endsection
