@extends('layouts.app')

@section('title', 'Storage Locations')

@section('content')
    @php
        $isFiltered = $search !== '' || $type || $status || $stock || $capacity;
        $typeList = implode(', ', \App\Models\StorageLocation::types());
        $alertParts = array_filter([
            $summary['capacity_alerts'] ? $summary['capacity_alerts'] . ' capacity' : null,
            $summary['temperature_alerts'] ? $summary['temperature_alerts'] . ' temperature' : null,
            $summary['inactive_stock_alerts'] ? $summary['inactive_stock_alerts'] . ' inactive with stock' : null,
        ]);
    @endphp

    <x-page-header
        eyebrow="Food Storage & Inventory Location"
        title="Storage Locations"
        description="Manage storage areas, see which inventory is kept where and monitor storage conditions.">
        <x-slot:actions>
            <a href="{{ route('storage.transfers.create') }}" class="ccc-btn ccc-btn-secondary">
                <x-icon name="arrow-right" /> Transfer Inventory
            </a>
            <a href="{{ route('storage.assignments.create') }}" class="ccc-btn ccc-btn-secondary">
                <x-icon name="inventory" /> Assign Inventory
            </a>
            <a href="{{ route('storage-locations.create') }}" class="ccc-btn ccc-btn-primary">
                <x-icon name="plus" /> Add Storage Location
            </a>
        </x-slot:actions>
    </x-page-header>

    @include('storage._tabs')

    {{-- Totals for all locations (the search and filters below do not change them) --}}
    <div class="ccc-stat-grid is-four ccc-mb">
        <x-stat-card label="Total storage locations"
                     :value="number_format($summary['total'])"
                     icon="storage"
                     :meta="$typeList" />
        <x-stat-card label="Active locations"
                     :value="number_format($summary['active'])"
                     icon="check-circle"
                     tone="success"
                     :meta="number_format($summary['inactive']) . ' inactive · not in use'" />
        <x-stat-card label="Inventory assignments"
                     :value="number_format($summary['assignments'])"
                     icon="inventory"
                     :href="route('storage.assignments.index')"
                     :meta="'In ' . $summary['stocked_locations'] . ' ' . \Illuminate\Support\Str::plural('location', $summary['stocked_locations'])"
                     :flag="$summary['unassigned_items'] ? $summary['unassigned_items'] . ' ' . \Illuminate\Support\Str::plural('item', $summary['unassigned_items']) . ' with unassigned stock' : null" />
        <x-stat-card label="Storage alerts"
                     :value="number_format($summary['alerts'])"
                     icon="alert"
                     :tone="$summary['alerts'] ? 'danger' : 'success'"
                     :href="route('storage.monitoring.index')"
                     :meta="$summary['alerts'] ? 'Locations needing attention: ' . implode(', ', $alertParts) : 'No capacity, temperature or stock issues'" />
    </div>

    @if ($legacyCount > 0)
        <div class="ccc-alert is-info" role="note">
            <x-icon name="info" />
            <div class="ccc-alert-content">
                {{ $legacyCount }} {{ \Illuminate\Support\Str::plural('location', $legacyCount) }} still {{ $legacyCount === 1 ? 'has' : 'have' }} a legacy item count from before inventory assignments existed.
                These counts have no unit and are not linked to stock, so they are not used in the figures above.
                They are kept on each location's details page until staff replace them with real assignments.
                <a href="{{ route('storage-locations.index', ['stock' => 'legacy']) }}" class="ccc-text-link">Show locations with no products assigned yet</a>
            </div>
        </div>
    @endif

    <section class="ccc-card ccc-card-clip" aria-label="Storage locations">
        <form method="GET" action="{{ route('storage-locations.index') }}" class="ccc-filters" role="search">
            <div class="ccc-field is-search">
                <label for="search" class="ccc-label">Search</label>
                <div class="ccc-input-icon-wrap">
                    <x-icon name="search" />
                    <input type="search" id="search" name="search" class="ccc-input"
                           value="{{ $search }}"
                           placeholder="Location name">
                </div>
            </div>

            <div class="ccc-field">
                <label for="type" class="ccc-label">Storage type</label>
                <select id="type" name="type" class="ccc-input">
                    <option value="">All types</option>
                    @foreach (\App\Models\StorageLocation::types() as $option)
                        <option value="{{ $option }}" @selected($type === $option)>{{ $option }}</option>
                    @endforeach
                </select>
            </div>

            <div class="ccc-field">
                <label for="status" class="ccc-label">Status</label>
                <select id="status" name="status" class="ccc-input">
                    <option value="">Active and inactive</option>
                    <option value="active" @selected($status === 'active')>Active</option>
                    <option value="inactive" @selected($status === 'inactive')>Inactive</option>
                </select>
            </div>

            <div class="ccc-field">
                <label for="stock" class="ccc-label">Assigned inventory</label>
                <select id="stock" name="stock" class="ccc-input">
                    <option value="">All locations</option>
                    @foreach (\App\Http\Controllers\Storage\StorageLocationController::STOCK_FILTERS as $value => $label)
                        <option value="{{ $value }}" @selected($stock === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div class="ccc-field">
                <label for="capacity" class="ccc-label">Capacity</label>
                <select id="capacity" name="capacity" class="ccc-input">
                    <option value="">Any capacity</option>
                    @foreach (\App\Http\Controllers\Storage\StorageLocationController::CAPACITY_FILTERS as $value => $label)
                        <option value="{{ $value }}" @selected($capacity === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div class="ccc-filter-actions">
                <button type="submit" class="ccc-btn ccc-btn-primary">
                    <x-icon name="filter" /> Filter
                </button>
                @if ($isFiltered)
                    <a href="{{ route('storage-locations.index') }}" class="ccc-btn ccc-btn-secondary">Reset</a>
                @endif
            </div>
        </form>

        @if ($locations->isEmpty() && $isFiltered)
            <x-empty-state icon="search" title="No storage locations match your filters">
                Try a different name, storage type, status or capacity filter.
                <x-slot:action>
                    <a href="{{ route('storage-locations.index') }}" class="ccc-btn ccc-btn-secondary">Clear filters</a>
                </x-slot:action>
            </x-empty-state>
        @elseif ($locations->isEmpty())
            <x-empty-state icon="storage" title="No storage locations found">
                Add a freezer, refrigerator or dry storage area to get started.
                <x-slot:action>
                    <a href="{{ route('storage-locations.create') }}" class="ccc-btn ccc-btn-primary">
                        <x-icon name="plus" /> Add Storage Location
                    </a>
                </x-slot:action>
            </x-empty-state>
        @else
            <div class="ccc-table-wrap">
                <table class="ccc-table">
                    <thead>
                        <tr>
                            <th scope="col">Location Name</th>
                            <th scope="col">Storage Type</th>
                            <th scope="col">Assigned Items</th>
                            <th scope="col">Capacity</th>
                            <th scope="col">Status</th>
                            <th scope="col" class="is-actions">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($locations as $location)
                            @php
                                $stored = $totals->get($location->id);
                                $usage = $usages[$location->id];
                            @endphp
                            <tr>
                                <td class="ccc-cell-wrap">
                                    <span class="ccc-cell-title">{{ $location->name }}</span>
                                    <span class="ccc-cell-sub">{{ \Illuminate\Support\Str::limit($location->description ?? '', 70) ?: 'No description' }}</span>
                                </td>
                                <td><span class="ccc-badge is-brand">{{ $location->type }}</span></td>
                                <td>
                                    {{-- Distinct products, then one total per unit (never kg + litres + pcs together) --}}
                                    @if ($stored)
                                        <a href="{{ route('storage-locations.show', $location) }}" class="ccc-cell-title"
                                           title="See the products in {{ $location->name }}">
                                            {{ $stored['items'] }} {{ \Illuminate\Support\Str::plural('product', $stored['items']) }}
                                        </a>
                                        <div class="ccc-unit-list ccc-mt-xs">
                                            @foreach ($stored['units'] as $unit => $amount)
                                                <span class="ccc-badge is-neutral">{{ \App\Models\StorageAssignment::formatQuantity($amount, $unit) }}</span>
                                            @endforeach
                                        </div>
                                    @else
                                        <span class="ccc-muted">No products assigned</span>
                                        @if ($location->quantity)
                                            <span class="ccc-cell-sub">Legacy count: {{ number_format($location->quantity) }} (not linked to stock)</span>
                                        @endif
                                    @endif
                                </td>
                                <td>
                                    @include('storage._capacity', ['usage' => $usage])
                                </td>
                                <td>
                                    @if ($location->is_active)
                                        <span class="ccc-badge is-success"><x-icon name="check-circle" /> Active</span>
                                    @else
                                        <span class="ccc-badge is-neutral"><x-icon name="close" /> Inactive</span>
                                    @endif
                                </td>
                                <td class="is-actions">
                                    <div class="ccc-table-actions">
                                        <a href="{{ route('storage-locations.show', $location) }}"
                                           class="ccc-btn ccc-btn-secondary ccc-btn-sm"
                                           title="View details of {{ $location->name }}">
                                            <x-icon name="eye" /> View
                                        </a>

                                        <a href="{{ route('storage-locations.edit', $location) }}" class="ccc-btn ccc-btn-soft ccc-btn-sm">
                                            <x-icon name="edit" /> Edit
                                        </a>

                                        <form method="POST"
                                              action="{{ route('storage-locations.destroy', $location) }}"
                                              class="ccc-inline-form"
                                              data-confirm="Delete this storage location?">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="ccc-btn ccc-btn-danger ccc-btn-sm">
                                                <x-icon name="trash" /> Delete
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{ $locations->links() }}
        @endif
    </section>
@endsection
