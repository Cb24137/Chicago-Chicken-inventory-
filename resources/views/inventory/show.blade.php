@extends('layouts.app')

@section('title', $inventoryItem->item_name)

@section('content')
    @php
        $level = $inventoryItem->stockLevel();
        $unit = $inventoryItem->unit;
    @endphp

    <x-page-header
        eyebrow="Food & Beverage Inventory"
        :title="$inventoryItem->item_name"
        :description="$inventoryItem->category . ' item, stocked in ' . $unit . '.'"
        :back="route('inventory.index')"
        back-label="Back to inventory">
        <x-slot:actions>
            @if ($level)
                <a href="{{ route('purchases.create', ['inventory_item_id' => $inventoryItem->id]) }}" class="ccc-btn ccc-btn-secondary">
                    <x-icon name="purchase" /> Reorder
                </a>
            @endif
            <a href="{{ route('inventory.edit', $inventoryItem->id) }}" class="ccc-btn ccc-btn-primary">
                <x-icon name="edit" /> Edit
            </a>
        </x-slot:actions>
    </x-page-header>

    <div class="ccc-grid-2">
        <section class="ccc-card" aria-labelledby="item-details-title">
            <div class="ccc-card-header" style="padding-bottom: 14px;">
                <h2 id="item-details-title" class="ccc-card-title"><x-icon name="inventory" /> Item details</h2>
                @if ($level === 'out')
                    <span class="ccc-badge is-danger"><x-icon name="alert" /> Out of Stock</span>
                @elseif ($level === 'low')
                    <span class="ccc-badge is-warning"><x-icon name="alert" /> Low Stock</span>
                @else
                    <span class="ccc-badge is-success"><x-icon name="check-circle" /> In Stock</span>
                @endif
            </div>

            <dl class="ccc-details">
                <div>
                    <dt>Item name</dt>
                    <dd>{{ $inventoryItem->item_name }}</dd>
                </div>
                <div>
                    <dt>Category</dt>
                    <dd>{{ $inventoryItem->category }}</dd>
                </div>
                <div>
                    <dt>Quantity in stock</dt>
                    <dd style="font-size: 20px;">{{ (float) $inventoryItem->quantity }} {{ $unit }}</dd>
                </div>
                <div>
                    <dt>Unit of measurement</dt>
                    <dd>{{ $unit }}</dd>
                </div>
                <div>
                    <dt>Minimum stock level</dt>
                    <dd>{{ (float) $inventoryItem->minimum_stock }} {{ $unit }}</dd>
                </div>
                <div>
                    <dt>Unit price</dt>
                    <dd>RM {{ number_format((float) $inventoryItem->unit_price, 2) }} / {{ $unit }}</dd>
                </div>
                <div>
                    <dt>Stock status</dt>
                    <dd>
                        @if ($level === 'out')
                            Out of stock
                        @elseif ($level === 'low')
                            Low stock · at or below the minimum level
                        @else
                            In stock
                        @endif
                    </dd>
                </div>
                <div>
                    <dt>Stock value</dt>
                    <dd>RM {{ number_format((float) $inventoryItem->quantity * (float) $inventoryItem->unit_price, 2) }}</dd>
                </div>
                <div>
                    <dt>Last updated</dt>
                    <dd>{{ $inventoryItem->updated_at?->format('d M Y, g:i A') ?? '—' }}</dd>
                </div>
            </dl>
        </section>

        <section class="ccc-card ccc-card-clip" aria-labelledby="item-orders-title">
            <div class="ccc-card-header">
                <div>
                    <h2 id="item-orders-title" class="ccc-card-title"><x-icon name="purchase" /> Recent purchase orders</h2>
                    <p class="ccc-card-subtitle">New orders use the unit price above</p>
                </div>
            </div>

            @if ($recentOrders->isEmpty())
                <x-empty-state icon="purchase" title="Not ordered yet" compact>
                    Purchase orders that include this item will be listed here.
                </x-empty-state>
            @else
                <ul class="ccc-approval-list" style="padding: 0 20px 16px;">
                    @foreach ($recentOrders as $line)
                        <li>
                            <div>
                                <a href="{{ route('purchases.show', $line->purchase_id) }}" class="ccc-cell-title">{{ $line->purchase->po_number }}</a>
                                <span class="ccc-cell-sub">
                                    {{ $line->purchase->supplier?->name ?? '—' }} · {{ $line->purchase->purchase_date->format('d M Y') }}
                                </span>
                            </div>
                            <span class="ccc-nowrap">
                                {{ $line->quantityLabel() }}{{ $line->unit_price !== null ? ' @ RM ' . number_format((float) $line->unit_price, 2) : '' }}
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>

    {{-- Module 3: where this item's stock is kept --}}
    @php
        $assignedTotal = $storage->sum(fn ($row) => (float) $row->quantity);
        $unassignedTotal = max(0, round((float) $inventoryItem->quantity - $assignedTotal, 2));
        $qty = fn ($value) => \App\Models\StorageAssignment::formatQuantity($value, $unit);
    @endphp

    @include('storage._styles')

    <section class="ccc-card ccc-card-clip" style="margin-top: 18px;" aria-labelledby="item-storage-title">
        <div class="ccc-card-header">
            <div>
                <h2 id="item-storage-title" class="ccc-card-title"><x-icon name="storage" /> Storage locations</h2>
                <p class="ccc-card-subtitle">Where this item's stock is kept. Storage does not change the stock total.</p>
            </div>
            <div class="ccc-button-row">
                @if ($unassignedTotal > 0)
                    <a href="{{ route('storage.assignments.create', ['inventory_item_id' => $inventoryItem->id]) }}" class="ccc-btn ccc-btn-primary ccc-btn-sm">
                        <x-icon name="plus" /> Assign to Storage
                    </a>
                @endif
                @if ($storage->isNotEmpty())
                    <a href="{{ route('storage.transfers.create', ['inventory_item_id' => $inventoryItem->id]) }}" class="ccc-btn ccc-btn-secondary ccc-btn-sm">
                        <x-icon name="arrow-right" /> Transfer
                    </a>
                @endif
            </div>
        </div>

        <dl class="ccc-storage-figures">
            <div>
                <dt>Total stock</dt>
                <dd>{{ $qty($inventoryItem->quantity) }}</dd>
            </div>
            <div>
                <dt>Assigned to storage</dt>
                <dd>{{ $qty($assignedTotal) }}</dd>
            </div>
            <div>
                <dt>Unassigned</dt>
                <dd class="{{ $unassignedTotal > 0 ? 'is-attention' : '' }}">{{ $qty($unassignedTotal) }}</dd>
            </div>
        </dl>

        @if ($storage->isEmpty())
            <x-empty-state icon="storage" title="Not assigned to a storage location" compact>
                Assign this item's stock to a freezer, refrigerator or dry storage area to track where it is kept.
            </x-empty-state>
        @else
            <div class="ccc-table-wrap">
                <table class="ccc-table is-compact">
                    <thead>
                        <tr>
                            <th scope="col">Storage location</th>
                            <th scope="col">Type</th>
                            <th scope="col" class="is-num">Quantity</th>
                            <th scope="col">Date assigned</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($storage as $row)
                            <tr>
                                <td>
                                    <a href="{{ route('storage-locations.show', $row->storage_location_id) }}" class="ccc-cell-title">{{ $row->storageLocation->name }}</a>
                                    @unless ($row->storageLocation->is_active)
                                        <span class="ccc-cell-sub">Inactive location</span>
                                    @endunless
                                </td>
                                <td>{{ $row->storageLocation->type }}</td>
                                <td class="is-num"><strong>{{ $qty($row->quantity) }}</strong></td>
                                <td>
                                    {{ $row->created_at?->format('d M Y') ?? '—' }}
                                    @if ($row->updated_at?->gt($row->created_at))
                                        <span class="ccc-cell-sub">Updated {{ $row->updated_at->format('d M Y') }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endsection
