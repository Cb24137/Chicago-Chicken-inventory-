@extends('layouts.app')

@section('title', 'Supplier Dashboard')

@section('content')
    {{-- Supplier portal home. Every figure comes from the database and only
         covers orders placed with this supplier. --}}
    @php
        $plural = fn (string $word, $count) => \Illuminate\Support\Str::plural($word, $count);
    @endphp

    <section class="ccc-hero is-compact">
        <div>
            <p class="ccc-eyebrow">Supplier workspace · {{ $supplier->name }}</p>
            <h1>Welcome back, {{ $user->name }}</h1>
            <p class="ccc-hero-text">
                Review the purchase orders Chicago Chicken City has placed with you, and approve or reject the ones waiting for your response.
            </p>
        </div>

        <div class="ccc-hero-meta">
            <span class="ccc-chip"><x-icon name="calendar" /> {{ now()->format('l, j F Y') }}</span>
            <a href="{{ route('notifications.index', $unreadCount > 0 ? ['filter' => 'unread'] : []) }}" class="ccc-chip is-link">
                <x-icon name="bell" /> {{ $unreadCount }} unread {{ $plural('notification', $unreadCount) }}
            </a>
        </div>
    </section>

    {{-- ========== Order monitoring ========== --}}
    <section class="ccc-section" aria-labelledby="orders-title">
        <div class="ccc-section-head">
            <h2 id="orders-title" class="ccc-section-title">Your purchase orders</h2>
            <p class="ccc-section-text">Live figures from the database</p>
        </div>

        <div class="ccc-stat-grid is-four">
            <x-stat-card
                label="Total purchase orders"
                :value="number_format($stats['total'])"
                icon="purchase"
                :href="route('supplier.orders.history')"
                meta="All orders placed with you" />

            <x-stat-card
                label="Pending orders"
                :value="number_format($stats['pending'])"
                icon="clock"
                :href="route('supplier.orders.pending')"
                :tone="$stats['pending'] > 0 ? 'warning' : null"
                meta="Waiting for you to approve or reject"
                :flag="$stats['pending'] > 0 ? 'Response needed' : null" />

            <x-stat-card
                label="Approved orders"
                :value="number_format($stats['approved'])"
                icon="check-circle"
                :href="route('supplier.orders.history', ['approval' => 'approved'])"
                tone="success"
                meta="Accepted by you" />

            <x-stat-card
                label="Rejected orders"
                :value="number_format($stats['rejected'])"
                icon="close"
                :href="route('supplier.orders.history', ['approval' => 'rejected'])"
                tone="danger"
                meta="Declined by you, with a reason" />
        </div>
    </section>

    {{-- ========== Pending purchase orders ========== --}}
    <section class="ccc-card ccc-card-clip ccc-mb" aria-labelledby="pending-title">
        <div class="ccc-card-header">
            <div>
                <h2 id="pending-title" class="ccc-card-title">
                    <x-icon name="clock" />
                    Pending Purchase Orders
                </h2>
                <p class="ccc-card-subtitle">
                    {{ $stats['pending'] }} {{ $plural('order', $stats['pending']) }} waiting for your response · oldest first
                </p>
            </div>
            @if ($stats['pending'] > $pendingOrders->count())
                <a href="{{ route('supplier.orders.pending') }}" class="ccc-btn ccc-btn-secondary ccc-btn-sm">
                    All pending orders
                </a>
            @endif
        </div>

        @if ($pendingOrders->isEmpty())
            <x-empty-state icon="check-circle" title="You're all caught up">
                There are no purchase orders waiting for your response. New orders from Chicago Chicken City will appear here.
                <x-slot:action>
                    <a href="{{ route('supplier.orders.history') }}" class="ccc-btn ccc-btn-secondary">
                        <x-icon name="purchase" /> View order history
                    </a>
                </x-slot:action>
            </x-empty-state>
        @else
            @include('supplier-portal.orders._pending-table', ['orders' => $pendingOrders])
        @endif
    </section>

    <div class="ccc-dash-grid">
        {{-- Recent decisions --}}
        <section class="ccc-card ccc-card-clip ccc-span-7" aria-labelledby="responses-title">
            <div class="ccc-card-header">
                <div>
                    <h2 id="responses-title" class="ccc-card-title">
                        <x-icon name="activity" />
                        Your recent responses
                    </h2>
                    <p class="ccc-card-subtitle">The last orders you approved or rejected</p>
                </div>
                <a href="{{ route('supplier.orders.history') }}" class="ccc-card-link">
                    Order history <x-icon name="arrow-right" />
                </a>
            </div>

            @if ($recentResponses->isEmpty())
                <x-empty-state icon="activity" title="No responses yet" compact>
                    Orders you approve or reject will be listed here.
                </x-empty-state>
            @else
                <div class="ccc-table-wrap">
                    <table class="ccc-table is-compact">
                        <thead>
                            <tr>
                                <th scope="col">Order / Items</th>
                                <th scope="col" class="is-num">Total (RM)</th>
                                <th scope="col">Decision</th>
                                <th scope="col">Responded</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($recentResponses as $order)
                                <tr>
                                    <td>
                                        <a href="{{ route('supplier.orders.show', $order) }}" class="ccc-cell-title ccc-nowrap">{{ $order->po_number }}</a>
                                        <span class="ccc-cell-sub">{{ $order->itemsSummary() }}</span>
                                    </td>
                                    <td class="is-num">{{ $order->isPriced() ? number_format((float) $order->total_cost, 2) : '—' }}</td>
                                    <td><x-approval-badge :purchase="$order" /></td>
                                    <td class="ccc-nowrap">
                                        <time datetime="{{ $order->approval_responded_at->toIso8601String() }}"
                                              title="{{ $order->approval_responded_at->format('d M Y, g:i A') }}">
                                            {{ $order->approval_responded_at->format('d M Y') }}
                                        </time>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <div class="ccc-span-5 ccc-stack">
            @include('dashboard._notifications', [
                'notificationTopics' => 'new and changed purchase orders',
                'notificationEmptyText' => 'New purchase orders from Chicago Chicken City will appear here.',
            ])
        </div>
    </div>

    @include('supplier-portal.orders._decision-dialogs')
@endsection
