@extends('layouts.app')

@section('title', 'Inventory Assignments')

@section('content')
    @php
        $isFiltered = $search !== '' || $category || $locationId;
        $qty = fn ($value, $unit) => \App\Models\StorageAssignment::formatQuantity($value, $unit);
    @endphp

    <x-page-header
        eyebrow="Food Storage & Inventory Location"
        title="Inventory Assignments"
        description="Which Module 1 inventory items are kept in which storage location, and which stock still needs a place.">
        <x-slot:actions>
            <a href="{{ route('storage.transfers.create') }}" class="ccc-btn ccc-btn-secondary">
                <x-icon name="arrow-right" /> Transfer Inventory
            </a>
            <a href="{{ route('storage.assignments.create') }}" class="ccc-btn ccc-btn-primary">
                <x-icon name="plus" /> Assign Inventory
            </a>
        </x-slot:actions>
    </x-page-header>

    @include('storage._tabs')

    <div class="ccc-stat-grid ccc-mb">
        <x-stat-card label="Inventory assignments"
                     :value="number_format($summary['assignments'])"
                     icon="storage"
                     meta="Item and location pairs" />
        <x-stat-card label="Items in storage"
                     :value="number_format($summary['items'])"
                     icon="inventory"
                     tone="success"
                     meta="Items with at least one location" />
        <x-stat-card label="Items with unassigned stock"
                     :value="number_format($summary['unassigned'])"
                     icon="alert"
                     :tone="$summary['unassigned'] ? 'warning' : null"
                     meta="Stock not yet placed in a location" />
    </div>

    <section class="ccc-card ccc-card-clip ccc-mb" aria-labelledby="assigned-title">
        <div class="ccc-card-header">
            <div>
                <h2 id="assigned-title" class="ccc-card-title"><x-icon name="storage" /> Assigned items</h2>
                <p class="ccc-card-subtitle">Quantities use each item's own unit</p>
            </div>
        </div>

        <form method="GET" action="{{ route('storage.assignments.index') }}" class="ccc-filters" role="search">
            <div class="ccc-field is-search">
                <label for="search" class="ccc-label">Search</label>
                <div class="ccc-input-icon-wrap">
                    <x-icon name="search" />
                    <input type="search" id="search" name="search" class="ccc-input" value="{{ $search }}" placeholder="Inventory item name">
                </div>
            </div>

            <div class="ccc-field">
                <label for="category" class="ccc-label">Category</label>
                <select id="category" name="category" class="ccc-input">
                    <option value="">All categories</option>
                    @foreach (\App\Models\InventoryItem::CATEGORIES as $option)
                        <option value="{{ $option }}" @selected($category === $option)>{{ $option }}</option>
                    @endforeach
                </select>
            </div>

            <div class="ccc-field">
                <label for="location" class="ccc-label">Storage location</label>
                <select id="location" name="location" class="ccc-input">
                    <option value="">All locations</option>
                    @foreach ($locations as $option)
                        <option value="{{ $option->id }}" @selected($locationId === $option->id)>{{ $option->name }}{{ $option->is_active ? '' : ' (inactive)' }}</option>
                    @endforeach
                </select>
            </div>

            <div class="ccc-filter-actions">
                <button type="submit" class="ccc-btn ccc-btn-primary"><x-icon name="filter" /> Filter</button>
                @if ($isFiltered)
                    <a href="{{ route('storage.assignments.index') }}" class="ccc-btn ccc-btn-secondary">Reset</a>
                @endif
            </div>
        </form>

        @if ($assignments->isEmpty())
            <x-empty-state icon="storage" :title="$isFiltered ? 'No assignments match your filters' : 'No inventory assigned yet'">
                {{ $isFiltered ? 'Try a different item name, category or location.' : 'Assign inventory items to storage locations to track where stock is kept.' }}
                <x-slot:action>
                    @if ($isFiltered)
                        <a href="{{ route('storage.assignments.index') }}" class="ccc-btn ccc-btn-secondary">Clear filters</a>
                    @else
                        <a href="{{ route('storage.assignments.create') }}" class="ccc-btn ccc-btn-primary"><x-icon name="plus" /> Assign Inventory</a>
                    @endif
                </x-slot:action>
            </x-empty-state>
        @else
            <div class="ccc-table-wrap">
                <table class="ccc-table">
                    <thead>
                        <tr>
                            <th scope="col">Inventory item</th>
                            <th scope="col">Storage location</th>
                            <th scope="col" class="is-num">Quantity</th>
                            <th scope="col">Date assigned</th>
                            <th scope="col" class="is-actions">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($assignments as $assignment)
                            <tr>
                                <td>
                                    <a href="{{ route('inventory.show', $assignment->inventory_item_id) }}" class="ccc-cell-title">{{ $assignment->inventoryItem->item_name }}</a>
                                    <span class="ccc-cell-sub">{{ $assignment->inventoryItem->category }} · stock {{ $qty($assignment->inventoryItem->quantity, $assignment->inventoryItem->unit) }}</span>
                                </td>
                                <td>
                                    <a href="{{ route('storage-locations.show', $assignment->storage_location_id) }}" class="ccc-cell-title">{{ $assignment->storageLocation->name }}</a>
                                    <span class="ccc-cell-sub">{{ $assignment->storageLocation->type }}{{ $assignment->storageLocation->is_active ? '' : ' · inactive' }}</span>
                                </td>
                                <td class="is-num"><strong>{{ $assignment->quantityLabel() }}</strong></td>
                                <td>
                                    {{ $assignment->created_at?->format('d M Y') ?? '—' }}
                                    @if ($assignment->updated_at?->gt($assignment->created_at))
                                        <span class="ccc-cell-sub">Updated {{ $assignment->updated_at->format('d M Y') }}</span>
                                    @endif
                                </td>
                                <td class="is-actions">
                                    @include('storage._assignment-actions', ['assignment' => $assignment])
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{ $assignments->links() }}
        @endif
    </section>

    <section id="unassigned" class="ccc-card ccc-card-clip" aria-labelledby="unassigned-title">
        <div class="ccc-card-header">
            <div>
                <h2 id="unassigned-title" class="ccc-card-title"><x-icon name="alert" /> Unassigned inventory</h2>
                <p class="ccc-card-subtitle">Stock in Module 1 that is not yet in any storage location (total stock minus assigned)</p>
            </div>
        </div>

        @if ($unassigned->isEmpty())
            <x-empty-state icon="check-circle" title="All stock is assigned" compact>
                {{ $isFiltered ? 'No matching items have unassigned stock.' : 'Every inventory item with stock has been placed in a storage location.' }}
            </x-empty-state>
        @else
            <div class="ccc-table-wrap">
                <table class="ccc-table is-compact">
                    <thead>
                        <tr>
                            <th scope="col">Inventory item</th>
                            <th scope="col">Category</th>
                            <th scope="col" class="is-num">Total stock</th>
                            <th scope="col" class="is-num">Assigned</th>
                            <th scope="col" class="is-num">Unassigned</th>
                            <th scope="col" class="is-actions">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($unassigned as $item)
                            <tr>
                                <td><a href="{{ route('inventory.show', $item->id) }}" class="ccc-cell-title">{{ $item->item_name }}</a></td>
                                <td>{{ $item->category }}</td>
                                <td class="is-num">{{ $qty($item->quantity, $item->unit) }}</td>
                                <td class="is-num">{{ $qty($item->assignedQuantity(), $item->unit) }}</td>
                                <td class="is-num"><strong>{{ $qty($item->unassignedQuantity(), $item->unit) }}</strong></td>
                                <td class="is-actions">
                                    <a href="{{ route('storage.assignments.create', ['inventory_item_id' => $item->id]) }}" class="ccc-btn ccc-btn-soft ccc-btn-sm">
                                        <x-icon name="plus" /> Assign
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{ $unassigned->fragment('unassigned')->links() }}
        @endif
    </section>
@endsection
