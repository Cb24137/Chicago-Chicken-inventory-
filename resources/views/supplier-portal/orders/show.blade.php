@extends('layouts.app')

@section('title', $order->po_number)

@section('content')
    @php
        $canRespond = auth()->user()->can('respond', $order);
    @endphp

    <x-page-header
        eyebrow="Purchase Order"
        :title="$order->po_number"
        :description="$order->items->count() . ' ' . \Illuminate\Support\Str::plural('item', $order->items->count()) . ', ordered by Chicago Chicken City on ' . $order->purchase_date->format('d M Y') . '. Approve or reject the whole order.'"
        :back="$order->isAwaitingApproval() ? route('supplier.orders.pending') : route('supplier.orders.history')"
        :back-label="$order->isAwaitingApproval() ? 'Back to pending orders' : 'Back to order history'">
        @if ($canRespond)
            <x-slot:actions>
                <button type="button" class="ccc-btn ccc-btn-success"
                        data-decision="approve"
                        data-action="{{ route('supplier.orders.approve', $order) }}"
                        data-href="#respond"
                        data-order="{{ $order->po_number }}"
                        data-summary="{{ $order->summaryText() }}"
                        data-version="{{ $version }}">
                    <x-icon name="check" /> Approve
                </button>
                <button type="button" class="ccc-btn ccc-btn-danger"
                        data-decision="reject"
                        data-action="{{ route('supplier.orders.reject', $order) }}"
                        data-href="#respond"
                        data-order="{{ $order->po_number }}"
                        data-summary="{{ $order->summaryText() }}"
                        data-version="{{ $version }}">
                    <x-icon name="close" /> Reject
                </button>
            </x-slot:actions>
        @endif
    </x-page-header>

    <div class="ccc-grid-2">
        <div class="ccc-stack">
            <section class="ccc-card" aria-labelledby="order-details-title">
                <div class="ccc-card-header" style="padding-bottom: 14px;">
                    <h2 id="order-details-title" class="ccc-card-title">
                        <x-icon name="purchase" /> Order details
                    </h2>
                    <x-approval-badge :purchase="$order" />
                </div>

                <dl class="ccc-details">
                    <div>
                        <dt>Order reference</dt>
                        <dd>{{ $order->po_number }}</dd>
                    </div>
                    <div>
                        <dt>Order date</dt>
                        <dd>{{ $order->purchase_date->format('d M Y') }}</dd>
                    </div>
                    <div>
                        <dt>Number of items</dt>
                        <dd>{{ $order->items->count() }}</dd>
                    </div>
                    <div>
                        <dt>Grand total</dt>
                        <dd style="font-size: 20px;">{{ $order->isPriced() ? 'RM ' . number_format((float) $order->total_cost, 2) : '—' }}</dd>
                    </div>
                    <div class="is-full">
                        <dt>Notes from Chicago Chicken City</dt>
                        <dd class="is-plain">{{ $order->notes ?: 'No notes added.' }}</dd>
                    </div>
                </dl>
            </section>

            {{-- The supplier approves or rejects all of these items together --}}
            <section class="ccc-card ccc-card-clip" aria-labelledby="order-items-title">
                <div class="ccc-card-header">
                    <h2 id="order-items-title" class="ccc-card-title">
                        <x-icon name="inventory" /> Ordered items
                    </h2>
                </div>

                <div class="ccc-table-wrap">
                    <table class="ccc-table is-compact">
                        <thead>
                            <tr>
                                <th scope="col">Product</th>
                                <th scope="col" class="is-num">Quantity</th>
                                <th scope="col">Unit</th>
                                <th scope="col" class="is-num">Unit price (RM)</th>
                                <th scope="col" class="is-num">Subtotal (RM)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($order->items as $line)
                                <tr>
                                    <td><span class="ccc-cell-title">{{ $line->item_name }}</span></td>
                                    <td class="is-num">{{ (float) $line->quantity }}</td>
                                    <td>{{ \App\Models\Purchase::UNITS[$line->unit] ?? $line->unit }}</td>
                                    <td class="is-num">{{ $line->unit_price !== null ? number_format((float) $line->unit_price, 2) : '—' }}</td>
                                    <td class="is-num"><strong>{{ $line->subtotal !== null ? number_format((float) $line->subtotal, 2) : '—' }}</strong></td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="ccc-items-total">
                                <td colspan="4">Grand total</td>
                                <td class="is-num">{{ $order->isPriced() ? 'RM ' . number_format((float) $order->total_cost, 2) : '—' }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </section>
        </div>

        <div class="ccc-stack">
            <section id="respond" class="ccc-card" aria-labelledby="approval-title">
                <div class="ccc-card-header">
                    <h2 id="approval-title" class="ccc-card-title">
                        <x-icon name="check-circle" /> Your response
                    </h2>
                </div>

                <dl class="ccc-details" style="margin-top: 12px;">
                    <div class="is-full">
                        <dt>Approval status</dt>
                        <dd><x-approval-badge :purchase="$order" /></dd>
                    </div>
                    <div class="is-full">
                        <dt>Response date</dt>
                        <dd>{{ $order->approval_responded_at?->format('d M Y, g:i A') ?? 'Not responded yet' }}</dd>
                    </div>
                    @if ($order->isRejected())
                        <div class="is-full">
                            <dt>Rejection reason</dt>
                            <dd class="is-plain">{{ $order->rejection_reason }}</dd>
                        </div>
                    @endif
                </dl>

                <div class="ccc-card-body">
                    @if ($canRespond)
                        <p class="ccc-muted ccc-mb">
                            Please approve the order if you can supply all of its items in the listed quantities, or reject the whole order with a reason.
                            Your decision is final once sent.
                        </p>
                        <div class="ccc-page-actions">
                            <button type="button" class="ccc-btn ccc-btn-success"
                                    data-decision="approve"
                                    data-action="{{ route('supplier.orders.approve', $order) }}"
                                    data-href="#respond"
                                    data-order="{{ $order->po_number }}"
                                    data-summary="{{ $order->summaryText() }}"
                                    data-version="{{ $version }}">
                                <x-icon name="check" /> Approve order
                            </button>
                            <button type="button" class="ccc-btn ccc-btn-danger"
                                    data-decision="reject"
                                    data-action="{{ route('supplier.orders.reject', $order) }}"
                                    data-href="#respond"
                                    data-order="{{ $order->po_number }}"
                                    data-summary="{{ $order->summaryText() }}"
                                    data-version="{{ $version }}">
                                <x-icon name="close" /> Reject order
                            </button>
                        </div>
                    @elseif ($order->approval_status === 'pending' && $order->status === 'cancelled')
                        <div class="ccc-alert is-warning ccc-mb-0">
                            <x-icon name="alert" />
                            <div class="ccc-alert-content">Chicago Chicken City cancelled this order before you responded. No response is needed.</div>
                        </div>
                    @elseif ($order->isApproved())
                        <div class="ccc-alert is-success ccc-mb-0">
                            <x-icon name="check-circle" />
                            <div class="ccc-alert-content">You approved this order. Chicago Chicken City has been notified.</div>
                        </div>
                    @elseif ($order->isRejected())
                        <div class="ccc-alert is-error ccc-mb-0">
                            <x-icon name="close" />
                            <div class="ccc-alert-content">You rejected this order. If Chicago Chicken City revises it, it will come back to you as a new pending order.</div>
                        </div>
                    @elseif ($order->approval_status === 'pending')
                        {{-- Older records only: ordered or received before approval was required --}}
                        <div class="ccc-alert is-info ccc-mb-0">
                            <x-icon name="info" />
                            <div class="ccc-alert-content">This order was {{ strtolower($order->statusLabel()) }} before you responded, so it can no longer be approved or rejected.</div>
                        </div>
                    @else
                        <div class="ccc-alert is-info ccc-mb-0">
                            <x-icon name="info" />
                            <div class="ccc-alert-content">This order was placed before supplier approval was introduced, so no response is needed.</div>
                        </div>
                    @endif
                </div>
            </section>

            <section class="ccc-card" aria-labelledby="fulfilment-title">
                <div class="ccc-card-header">
                    <h2 id="fulfilment-title" class="ccc-card-title">
                        <x-icon name="receive" /> Order fulfilment
                    </h2>
                    <x-status-badge :status="$order->status" />
                </div>
                <div class="ccc-card-body">
                    <p class="ccc-muted ccc-mb-0">
                        @switch($order->status)
                            @case('received')
                                Chicago Chicken City received the goods{{ $order->received_at ? ' on ' . $order->received_at->format('d M Y') : '' }}.
                                @break
                            @case('ordered')
                                The order has been placed and the goods are expected.
                                @break
                            @case('cancelled')
                                This order was cancelled by Chicago Chicken City.
                                @break
                            @default
                                The order has not been sent for delivery yet.
                        @endswitch
                        Approving an order does not mark the goods as delivered.
                    </p>
                </div>
            </section>
        </div>
    </div>

    @if ($canRespond)
        @include('supplier-portal.orders._decision-dialogs', [
            'order' => $order,
            'version' => $version,
            'openReject' => $errors->has('rejection_reason'),
        ])
    @endif
@endsection
