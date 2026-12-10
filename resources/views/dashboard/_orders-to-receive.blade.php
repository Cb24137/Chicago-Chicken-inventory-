<section class="ccc-card ccc-card-clip {{ $span ?? '' }}" aria-labelledby="orders-to-receive-title">
    <div class="ccc-card-header">
        <div>
            <h2 id="orders-to-receive-title" class="ccc-card-title">
                <x-icon name="purchase" />
                Orders to Receive
            </h2>
            <p class="ccc-card-subtitle">
                {{ $openOrderCount }} pending or ordered
                @if ($openOrderCount > ($openOrderUnpriced ?? 0))
                    · RM {{ number_format($openOrderValue, 2) }} committed{{ ($openOrderUnpriced ?? 0) > 0 ? ' (priced orders)' : '' }}
                @endif
                · oldest first
            </p>
        </div>
        <a href="{{ route('purchases.index') }}" class="ccc-btn ccc-btn-secondary ccc-btn-sm">
            All purchase orders
        </a>
    </div>

    <div class="ccc-card-body" style="padding: 12px 0 0;">
        @if ($ordersToReceive->isEmpty())
            <x-empty-state icon="purchase" title="No orders waiting" compact>
                Every purchase order has been received or cancelled.
                <x-slot:action>
                    <a href="{{ route('purchases.create') }}" class="ccc-btn ccc-btn-primary ccc-btn-sm">
                        <x-icon name="plus" /> Create Purchase Order
                    </a>
                </x-slot:action>
            </x-empty-state>
        @else
            <div class="ccc-table-wrap">
                <table class="ccc-table is-compact">
                    <thead>
                        <tr>
                            <th scope="col">Order / Items</th>
                            <th scope="col">Supplier / Ordered</th>
                            <th scope="col" class="is-num">Total (RM)</th>
                            <th scope="col">Status</th>
                            <th scope="col" class="is-actions"><span class="ccc-visually-hidden">Receive</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($ordersToReceive as $purchase)
                            <tr>
                                <td>
                                    <a href="{{ route('purchases.show', $purchase) }}" class="ccc-cell-title ccc-nowrap">{{ $purchase->po_number }}</a>
                                    <span class="ccc-cell-sub">{{ $purchase->itemsSummary() }}</span>
                                </td>
                                <td>
                                    {{ $purchase->supplier?->name ?? '—' }}
                                    <span class="ccc-cell-sub ccc-nowrap">{{ $purchase->purchase_date->format('d M Y') }}</span>
                                </td>
                                <td class="is-num" @unless ($purchase->isPriced()) title="Priced when received" @endunless>
                                    {{ $purchase->isPriced() ? number_format((float) $purchase->total_cost, 2) : '—' }}
                                </td>
                                <td>
                                    <x-status-badge :status="$purchase->status" />
                                    @if ($purchase->isRejected())
                                        <x-approval-badge :purchase="$purchase" class="ccc-badge-sm ccc-mt-xs" />
                                    @endif
                                </td>
                                <td class="is-actions">
                                    @if ($purchase->canBeReceived())
                                        {{-- Opens the receive panel, where the delivery's expiry date can be entered --}}
                                        <a href="{{ route('purchases.show', $purchase) }}#receive"
                                           class="ccc-btn ccc-btn-success ccc-btn-sm ccc-btn-icon"
                                           title="Receive {{ $purchase->po_number }}">
                                            <x-icon name="receive" />
                                            <span class="ccc-visually-hidden">Receive {{ $purchase->po_number }}</span>
                                        </a>
                                    @else
                                        {{-- Rejected by the supplier: revise, resubmit or cancel it first --}}
                                        <a href="{{ route('purchases.show', $purchase) }}#approval"
                                           class="ccc-btn ccc-btn-secondary ccc-btn-sm ccc-btn-icon"
                                           title="Review {{ $purchase->po_number }}">
                                            <x-icon name="eye" />
                                            <span class="ccc-visually-hidden">Review {{ $purchase->po_number }}</span>
                                        </a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</section>
