@extends('layouts.app')

@section('title', $supplier->name)

@section('content')
    <x-page-header
        eyebrow="Supplier Management"
        :title="$supplier->name"
        :description="$summary['orders'] . ' purchase ' . \Illuminate\Support\Str::plural('order', $summary['orders']) . ' placed with this supplier.'"
        :back="route('suppliers.index')"
        back-label="Back to suppliers">
        <x-slot:actions>
            <a href="{{ route('purchases.create', ['supplier_id' => $supplier->id]) }}" class="ccc-btn ccc-btn-secondary">
                <x-icon name="plus" /> New Order
            </a>
            <a href="{{ route('suppliers.edit', $supplier) }}" class="ccc-btn ccc-btn-primary">
                <x-icon name="edit" /> Edit
            </a>
        </x-slot:actions>
    </x-page-header>

    <div class="ccc-grid-2 ccc-mb">
        <section class="ccc-card" aria-labelledby="supplier-details-title">
            <div class="ccc-card-header" style="padding-bottom: 14px;">
                <h2 id="supplier-details-title" class="ccc-card-title"><x-icon name="supplier" /> Supplier details</h2>
                @if ($supplier->account)
                    <span class="ccc-badge {{ $supplier->account->is_active ? 'is-success' : 'is-neutral' }}">
                        <x-icon name="user" /> Portal {{ $supplier->account->is_active ? 'active' : 'disabled' }}
                    </span>
                @endif
            </div>

            <dl class="ccc-details">
                <div class="is-full">
                    <dt>Supplier name</dt>
                    <dd>{{ $supplier->name }}</dd>
                </div>
                <div>
                    <dt>Phone</dt>
                    <dd>{{ $supplier->phone ?: '—' }}</dd>
                </div>
                <div>
                    <dt>Email</dt>
                    <dd>{{ $supplier->email ?: '—' }}</dd>
                </div>
                <div class="is-full">
                    <dt>Address</dt>
                    <dd class="is-plain">{{ $supplier->address ?: '—' }}</dd>
                </div>
                <div class="is-full">
                    <dt>Products supplied</dt>
                    <dd class="is-plain">{{ $supplier->products_supplied ?: '—' }}</dd>
                </div>
            </dl>
        </section>

        <section class="ccc-card" aria-labelledby="supplier-summary-title">
            <div class="ccc-card-header">
                <h2 id="supplier-summary-title" class="ccc-card-title"><x-icon name="chart" /> Order summary</h2>
            </div>

            <dl class="ccc-details" style="margin-top: 12px;">
                <div>
                    <dt>Purchase orders</dt>
                    <dd>{{ $summary['orders'] }}</dd>
                </div>
                <div>
                    <dt>Awaiting delivery</dt>
                    <dd>{{ $summary['open'] }}</dd>
                </div>
                <div>
                    <dt>Waiting for approval</dt>
                    <dd>{{ $summary['stats']['pending'] }}</dd>
                </div>
                <div>
                    <dt>Approved · Rejected</dt>
                    <dd>{{ $summary['stats']['approved'] }} · {{ $summary['stats']['rejected'] }}</dd>
                </div>
                <div class="is-full">
                    <dt>Spent on received orders</dt>
                    <dd style="font-size: 20px;">RM {{ number_format((float) $summary['received'], 2) }}</dd>
                </div>
            </dl>
        </section>
    </div>

    <section class="ccc-card ccc-card-clip" aria-labelledby="supplier-orders-title">
        <div class="ccc-card-header">
            <div>
                <h2 id="supplier-orders-title" class="ccc-card-title"><x-icon name="purchase" /> Purchase orders</h2>
                <p class="ccc-card-subtitle">Newest first</p>
            </div>
            <a href="{{ route('purchases.index', ['supplier_id' => $supplier->id]) }}" class="ccc-card-link">
                Search these orders <x-icon name="arrow-right" />
            </a>
        </div>

        @if ($orders->isEmpty())
            <x-empty-state icon="purchase" title="No purchase orders yet" compact>
                Orders placed with {{ $supplier->name }} will be listed here.
            </x-empty-state>
        @else
            <div class="ccc-table-wrap">
                <table class="ccc-table is-compact">
                    <thead>
                        <tr>
                            <th scope="col">Order Number</th>
                            <th scope="col">Purchase Date</th>
                            <th scope="col">Items</th>
                            <th scope="col" class="is-num">Grand Total (RM)</th>
                            <th scope="col">Status</th>
                            <th scope="col">Supplier Approval</th>
                            <th scope="col" class="is-actions"><span class="ccc-visually-hidden">View</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($orders as $order)
                            <tr>
                                <td><a href="{{ route('purchases.show', $order) }}" class="ccc-cell-title ccc-nowrap">{{ $order->po_number }}</a></td>
                                <td class="ccc-nowrap">{{ $order->purchase_date->format('d M Y') }}</td>
                                <td class="ccc-cell-wrap"><x-order-items :purchase="$order" :limit="3" /></td>
                                <td class="is-num"><strong>{{ $order->isPriced() ? number_format((float) $order->total_cost, 2) : '—' }}</strong></td>
                                <td><x-status-badge :status="$order->status" /></td>
                                <td><x-approval-badge :purchase="$order" /></td>
                                <td class="is-actions">
                                    <a href="{{ route('purchases.show', $order) }}" class="ccc-btn ccc-btn-secondary ccc-btn-sm ccc-btn-icon" title="View {{ $order->po_number }}">
                                        <x-icon name="eye" />
                                        <span class="ccc-visually-hidden">View {{ $order->po_number }}</span>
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
