@extends('layouts.app')

@section('title', 'Order History')

@section('content')
    @php
        $isFiltered = collect($filters)->filter(fn ($value) => filled($value))->isNotEmpty();
    @endphp

    <x-page-header
        eyebrow="Purchase Management"
        title="Order History"
        description="Every purchase order Chicago Chicken City has placed with you, and your responses." />

    <section class="ccc-card ccc-card-clip" aria-label="Order history">
        <form method="GET" action="{{ route('supplier.orders.history') }}" class="ccc-filters" role="search">
            <div class="ccc-field is-search">
                <label for="search" class="ccc-label">Search</label>
                <div class="ccc-input-icon-wrap">
                    <x-icon name="search" />
                    <input type="search" id="search" name="search" class="ccc-input"
                           value="{{ $filters['search'] }}"
                           placeholder="Order number or product">
                </div>
            </div>

            <div class="ccc-field">
                <label for="approval" class="ccc-label">Approval status</label>
                <select id="approval" name="approval" class="ccc-input">
                    <option value="">All statuses</option>
                    @foreach ($approvalStatuses as $value => $label)
                        <option value="{{ $value }}" @selected($filters['approval'] === $value)>{{ $label }}</option>
                    @endforeach
                    <option value="none" @selected($filters['approval'] === 'none')>Before supplier approval</option>
                </select>
            </div>

            <div class="ccc-field is-date">
                <label for="from" class="ccc-label">From date</label>
                <input type="date" id="from" name="from" class="ccc-input" value="{{ $filters['from'] }}">
            </div>

            <div class="ccc-field is-date">
                <label for="to" class="ccc-label">To date</label>
                <input type="date" id="to" name="to" class="ccc-input" value="{{ $filters['to'] }}">
            </div>

            <div class="ccc-filter-actions">
                <button type="submit" class="ccc-btn ccc-btn-primary">
                    <x-icon name="filter" /> Filter
                </button>
                @if ($isFiltered)
                    <a href="{{ route('supplier.orders.history') }}" class="ccc-btn ccc-btn-secondary">Reset</a>
                @endif
            </div>
        </form>

        @if ($orders->isEmpty())
            @if ($isFiltered)
                <x-empty-state icon="search" title="No orders match your filters">
                    Try a different order number, approval status or date range.
                    <x-slot:action>
                        <a href="{{ route('supplier.orders.history') }}" class="ccc-btn ccc-btn-secondary">Clear filters</a>
                    </x-slot:action>
                </x-empty-state>
            @else
                <x-empty-state icon="purchase" title="No purchase orders yet">
                    Orders that Chicago Chicken City places with you will be listed here.
                </x-empty-state>
            @endif
        @else
            <div class="ccc-table-wrap">
                <table class="ccc-table is-compact">
                    <thead>
                        <tr>
                            <th scope="col">Order Number / Date</th>
                            <th scope="col">Items</th>
                            <th scope="col" class="is-num">Grand Total (RM)</th>
                            <th scope="col">Approval Status</th>
                            <th scope="col">Response Date</th>
                            <th scope="col" class="is-actions">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($orders as $order)
                            <tr>
                                <td>
                                    <a href="{{ route('supplier.orders.show', $order) }}" class="ccc-cell-title ccc-nowrap">{{ $order->po_number }}</a>
                                    <span class="ccc-cell-sub ccc-nowrap">{{ $order->purchase_date->format('d M Y') }}</span>
                                </td>
                                <td class="ccc-cell-wrap"><x-order-items :purchase="$order" :limit="3" /></td>
                                <td class="is-num">
                                    <strong>{{ $order->isPriced() ? number_format((float) $order->total_cost, 2) : '—' }}</strong>
                                </td>
                                <td>
                                    <x-approval-badge :purchase="$order" />
                                    @if ($order->isRejected() && $order->rejection_reason)
                                        <span class="ccc-cell-sub ccc-cell-reason">{{ \Illuminate\Support\Str::limit($order->rejection_reason, 60) }}</span>
                                    @endif
                                </td>
                                <td class="ccc-nowrap">{{ $order->approval_responded_at?->format('d M Y') ?? '—' }}</td>
                                <td class="is-actions">
                                    <a href="{{ route('supplier.orders.show', $order) }}"
                                       class="ccc-btn ccc-btn-secondary ccc-btn-sm"
                                       title="View details of {{ $order->po_number }}">
                                        <x-icon name="eye" />
                                        <span>View<span class="ccc-visually-hidden"> details of {{ $order->po_number }}</span></span>
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{ $orders->links() }}
        @endif
    </section>
@endsection
