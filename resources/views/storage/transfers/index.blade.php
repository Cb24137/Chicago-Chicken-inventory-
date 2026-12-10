@extends('layouts.app')

@section('title', 'Inventory Transfers')

@section('content')
    @php $isFiltered = $search !== '' || $locationId; @endphp

    <x-page-header
        eyebrow="Food Storage & Inventory Location"
        title="Inventory Transfers"
        description="Stock moved between storage locations. Transfers never change an item's total stock.">
        <x-slot:actions>
            <a href="{{ route('storage.transfers.create') }}" class="ccc-btn ccc-btn-primary">
                <x-icon name="arrow-right" /> Transfer Inventory
            </a>
        </x-slot:actions>
    </x-page-header>

    @include('storage._tabs')

    <section class="ccc-card ccc-card-clip" aria-labelledby="transfers-title">
        <div class="ccc-card-header">
            <div>
                <h2 id="transfers-title" class="ccc-card-title"><x-icon name="arrow-right" /> Transfer history</h2>
                <p class="ccc-card-subtitle">Newest first · {{ number_format($transfers->total()) }} {{ \Illuminate\Support\Str::plural('transfer', $transfers->total()) }}{{ $isFiltered ? ' match your filters' : ' recorded' }}</p>
            </div>
        </div>

        <form method="GET" action="{{ route('storage.transfers.index') }}" class="ccc-filters" role="search">
            <div class="ccc-field is-search">
                <label for="search" class="ccc-label">Search</label>
                <div class="ccc-input-icon-wrap">
                    <x-icon name="search" />
                    <input type="search" id="search" name="search" class="ccc-input" value="{{ $search }}" placeholder="Inventory item name">
                </div>
            </div>

            <div class="ccc-field">
                <label for="location" class="ccc-label">Location (from or to)</label>
                <select id="location" name="location" class="ccc-input">
                    <option value="">All locations</option>
                    @foreach ($locations as $option)
                        <option value="{{ $option->id }}" @selected($locationId === $option->id)>{{ $option->name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="ccc-filter-actions">
                <button type="submit" class="ccc-btn ccc-btn-primary"><x-icon name="filter" /> Filter</button>
                @if ($isFiltered)
                    <a href="{{ route('storage.transfers.index') }}" class="ccc-btn ccc-btn-secondary">Reset</a>
                @endif
            </div>
        </form>

        @if ($transfers->isEmpty())
            <x-empty-state icon="arrow-right" :title="$isFiltered ? 'No transfers match your filters' : 'No transfers yet'">
                {{ $isFiltered ? 'Try a different item name or location.' : 'Transfers between storage locations will be listed here.' }}
            </x-empty-state>
        @else
            <div class="ccc-table-wrap">
                <table class="ccc-table">
                    <thead>
                        <tr>
                            <th scope="col">Date &amp; time</th>
                            <th scope="col">Inventory item</th>
                            <th scope="col" class="is-num">Quantity</th>
                            <th scope="col">From</th>
                            <th scope="col">To</th>
                            <th scope="col">Reason</th>
                            <th scope="col">Transferred by</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($transfers as $transfer)
                            <tr>
                                <td class="ccc-nowrap">{{ $transfer->created_at->format('d M Y, g:i A') }}</td>
                                <td>
                                    @if ($transfer->inventory_item_id)
                                        <a href="{{ route('inventory.show', $transfer->inventory_item_id) }}" class="ccc-cell-title">{{ $transfer->item_name }}</a>
                                    @else
                                        <span class="ccc-cell-title">{{ $transfer->item_name }}</span>
                                    @endif
                                </td>
                                <td class="is-num"><strong>{{ $transfer->quantityLabel() }}</strong></td>
                                <td>@include('storage._location-link', ['id' => $transfer->from_location_id, 'name' => $transfer->from_location_name])</td>
                                <td>@include('storage._location-link', ['id' => $transfer->to_location_id, 'name' => $transfer->to_location_name])</td>
                                <td class="ccc-cell-wrap">{{ $transfer->reason ?: '—' }}</td>
                                <td>{{ $transfer->user?->name ?? 'Unknown user' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{ $transfers->links() }}
        @endif
    </section>
@endsection
