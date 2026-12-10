{{-- Orders waiting for the supplier's answer, with View / Approve / Reject.
     Approve and Reject open the confirmation dialogs (supplier.orders._decision-dialogs).
     Each button carries the version of the order its row shows (C6): needs
     $orderVersions (order id => version), worked out by the page's controller. --}}
<div class="ccc-table-wrap">
    <table class="ccc-table is-compact ccc-supplier-table">
        <thead>
            <tr>
                <th scope="col">Order Number</th>
                <th scope="col">Order Date</th>
                <th scope="col">Items (quantity @ unit price)</th>
                <th scope="col" class="is-num">Grand Total (RM)</th>
                <th scope="col">Approval Status</th>
                <th scope="col" class="is-actions">Actions</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($orders as $order)
                @php
                    $summary = $order->summaryText();
                    $version = $orderVersions[$order->getKey()];
                @endphp
                <tr>
                    <td>
                        <a href="{{ route('supplier.orders.show', $order) }}" class="ccc-cell-title ccc-nowrap">{{ $order->po_number }}</a>
                    </td>
                    <td class="ccc-nowrap">{{ $order->purchase_date->format('d M Y') }}</td>
                    {{-- The supplier answers for the whole order, so every item is listed --}}
                    <td class="ccc-cell-wrap"><x-order-items :purchase="$order" prices /></td>
                    <td class="is-num">
                        <strong>{{ $order->isPriced() ? number_format((float) $order->total_cost, 2) : '—' }}</strong>
                    </td>
                    <td><x-approval-badge :purchase="$order" /></td>
                    <td class="is-actions">
                        <div class="ccc-table-actions">
                            <a href="{{ route('supplier.orders.show', $order) }}"
                               class="ccc-btn ccc-btn-secondary ccc-btn-sm"
                               title="View details of {{ $order->po_number }}">
                                <x-icon name="eye" />
                                <span>View<span class="ccc-visually-hidden"> details of {{ $order->po_number }}</span></span>
                            </a>
                            <button type="button"
                                    class="ccc-btn ccc-btn-success ccc-btn-sm"
                                    data-decision="approve"
                                    data-action="{{ route('supplier.orders.approve', $order) }}"
                                    data-href="{{ route('supplier.orders.show', $order) }}#respond"
                                    data-order="{{ $order->po_number }}"
                                    data-summary="{{ $summary }}"
                                    data-version="{{ $version }}">
                                <x-icon name="check" />
                                <span>Approve<span class="ccc-visually-hidden"> {{ $order->po_number }}</span></span>
                            </button>
                            <button type="button"
                                    class="ccc-btn ccc-btn-danger ccc-btn-sm"
                                    data-decision="reject"
                                    data-action="{{ route('supplier.orders.reject', $order) }}"
                                    data-href="{{ route('supplier.orders.show', $order) }}#respond"
                                    data-order="{{ $order->po_number }}"
                                    data-summary="{{ $summary }}"
                                    data-version="{{ $version }}">
                                <x-icon name="close" />
                                <span>Reject<span class="ccc-visually-hidden"> {{ $order->po_number }}</span></span>
                            </button>
                        </div>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
