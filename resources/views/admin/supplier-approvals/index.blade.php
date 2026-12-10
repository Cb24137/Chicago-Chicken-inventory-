@extends('layouts.app')

@section('title', 'Supplier Approvals')

@section('content')
    @php
        $isFiltered = collect($filters)->filter(fn ($value) => filled($value))->isNotEmpty();
        $plural = fn (string $word, int $count) => \Illuminate\Support\Str::plural($word, $count);
    @endphp

    <x-page-header
        eyebrow="Administration · Admin only"
        title="Supplier Approvals"
        description="Orders waiting for a supplier's answer, and every approval or rejection suppliers have sent. Only suppliers can approve or reject.">
        <x-slot:actions>
            <a href="{{ route('admin.supplier-accounts.index') }}" class="ccc-btn ccc-btn-secondary">
                <x-icon name="lock" /> Supplier Accounts
            </a>
            <a href="{{ route('purchases.index') }}" class="ccc-btn ccc-btn-secondary">
                <x-icon name="purchase" /> All Purchase Orders
            </a>
        </x-slot:actions>
    </x-page-header>

    <div class="ccc-stat-grid is-four ccc-mb">
        <x-stat-card label="Awaiting supplier" :value="number_format($summary['awaiting'])" icon="clock"
                     :href="route('admin.supplier-approvals.index', ['approval' => 'pending'])"
                     :tone="$summary['awaiting'] > 0 ? 'warning' : null"
                     meta="Waiting for the supplier to approve or reject" />
        <x-stat-card label="Approved" :value="number_format($summary['approved'])" icon="check-circle" tone="success"
                     :href="route('admin.supplier-approvals.index', ['approval' => 'approved'])"
                     meta="Accepted by suppliers" />
        <x-stat-card label="Rejected" :value="number_format($summary['rejected'])" icon="close" tone="danger"
                     :href="route('admin.supplier-approvals.index', ['approval' => 'rejected'])"
                     meta="Declined, with a reason" />
        <x-stat-card label="Waiting without a login" :value="number_format($summary['noAccount'])" icon="alert"
                     :href="route('admin.supplier-accounts.index')"
                     :tone="$summary['noAccount'] > 0 ? 'warning' : null"
                     :meta="'Awaiting ' . $plural('order', $summary['noAccount']) . ' whose supplier has no active account'" />
    </div>

    <section class="ccc-card ccc-card-clip" aria-label="Supplier responses">
        <form method="GET" action="{{ route('admin.supplier-approvals.index') }}" class="ccc-filters" role="search">
            <div class="ccc-field is-search">
                <label for="search" class="ccc-label">Search</label>
                <div class="ccc-input-icon-wrap">
                    <x-icon name="search" />
                    <input type="search" id="search" name="search" class="ccc-input"
                           value="{{ $filters['search'] }}"
                           placeholder="PO number, product or supplier">
                </div>
            </div>

            <div class="ccc-field">
                <label for="approval" class="ccc-label">Approval status</label>
                <select id="approval" name="approval" class="ccc-input">
                    <option value="">All statuses</option>
                    @foreach ($approvalStatuses as $value => $label)
                        <option value="{{ $value }}" @selected($filters['approval'] === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div class="ccc-field">
                <label for="supplier_id" class="ccc-label">Supplier</label>
                <select id="supplier_id" name="supplier_id" class="ccc-input">
                    <option value="">All suppliers</option>
                    @foreach ($suppliers as $supplier)
                        <option value="{{ $supplier->id }}" @selected($filters['supplierId'] === $supplier->id)>{{ $supplier->name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="ccc-filter-actions">
                <button type="submit" class="ccc-btn ccc-btn-primary">
                    <x-icon name="filter" /> Filter
                </button>
                @if ($isFiltered)
                    <a href="{{ route('admin.supplier-approvals.index') }}" class="ccc-btn ccc-btn-secondary">Reset</a>
                @endif
            </div>
        </form>

        @if ($orders->isEmpty())
            <x-empty-state :icon="$isFiltered ? 'search' : 'check-circle'"
                           :title="$isFiltered ? 'No orders match your filters' : 'No supplier approvals yet'">
                {{ $isFiltered
                    ? 'Try a different status, supplier or search term.'
                    : 'New purchase orders appear here while they wait for the supplier, then with the supplier’s answer.' }}
            </x-empty-state>
        @else
            <div class="ccc-table-wrap">
                <table class="ccc-table is-compact">
                    <thead>
                        <tr>
                            <th scope="col">PO Number / Date</th>
                            <th scope="col">Supplier</th>
                            <th scope="col">Items</th>
                            <th scope="col" class="is-num">Grand Total (RM)</th>
                            <th scope="col">Approval</th>
                            <th scope="col">Response</th>
                            <th scope="col" class="is-actions"><span class="ccc-visually-hidden">View</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($orders as $order)
                            <tr>
                                <td>
                                    <a href="{{ route('purchases.show', $order) }}" class="ccc-cell-title ccc-nowrap">{{ $order->po_number }}</a>
                                    <span class="ccc-cell-sub ccc-nowrap">{{ $order->purchase_date->format('d M Y') }}</span>
                                </td>
                                <td class="ccc-cell-min">
                                    {{ $order->supplier?->name ?? '—' }}
                                    @if (! $order->supplier?->account)
                                        <span class="ccc-cell-sub">No portal account</span>
                                    @elseif (! $order->supplier->account->is_active)
                                        <span class="ccc-cell-sub">Portal account disabled</span>
                                    @endif
                                </td>
                                <td class="ccc-cell-wrap"><x-order-items :purchase="$order" :limit="3" /></td>
                                <td class="is-num">
                                    @if ($order->isPriced())
                                        <strong>{{ number_format((float) $order->total_cost, 2) }}</strong>
                                    @else
                                        <span class="ccc-muted">—</span>
                                    @endif
                                </td>
                                <td><x-approval-badge :purchase="$order" /></td>
                                <td class="ccc-cell-wrap">
                                    @if ($order->approval_responded_at)
                                        <span class="ccc-nowrap">{{ $order->approval_responded_at->format('d M Y, g:i A') }}</span>
                                        <span class="ccc-cell-sub">by {{ $order->approvalResponder?->name ?? 'a former account' }}</span>
                                        @if ($order->isRejected())
                                            <span class="ccc-cell-sub ccc-cell-reason">“{{ \Illuminate\Support\Str::limit($order->rejection_reason, 90) }}”</span>
                                        @endif
                                    @elseif ($order->isAwaitingApproval())
                                        <span class="ccc-muted">Waiting {{ $order->purchase_date->isToday() ? 'since today' : 'for ' . $order->purchase_date->diffForHumans(null, true) }}</span>
                                    @else
                                        <span class="ccc-muted">—</span>
                                    @endif
                                </td>
                                <td class="is-actions">
                                    <a href="{{ route('purchases.show', $order) }}"
                                       class="ccc-btn ccc-btn-secondary ccc-btn-sm ccc-btn-icon"
                                       title="View {{ $order->po_number }}">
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
