{{-- Supplier approval monitor: orders waiting for a supplier and the latest answers --}}
@php
    $approvals = $supplierApprovals;
    $figures = [
        ['label' => 'Awaiting supplier', 'count' => $approvals['awaiting'], 'tone' => 'warning', 'href' => route('admin.supplier-approvals.index', ['approval' => 'pending'])],
        ['label' => 'Approved · ' . $period->label(), 'count' => $approvals['approved'], 'tone' => 'good', 'href' => route('admin.supplier-approvals.index', ['approval' => 'approved'])],
        ['label' => 'Rejected · ' . $period->label(), 'count' => $approvals['rejected'], 'tone' => 'critical', 'href' => route('admin.supplier-approvals.index', ['approval' => 'rejected'])],
        ['label' => 'Active supplier logins', 'count' => $approvals['activeAccounts'], 'tone' => 'info', 'href' => route('admin.supplier-accounts.index')],
    ];
@endphp

<section class="ccc-card ccc-mb" aria-labelledby="supplier-approvals-title">
    <div class="ccc-card-header">
        <div>
            <h2 id="supplier-approvals-title" class="ccc-card-title"><x-icon name="check-circle" /> Supplier approvals</h2>
            <p class="ccc-card-subtitle">
                Orders waiting for a supplier's answer and their latest responses · only suppliers can approve or reject
            </p>
        </div>
        <a href="{{ route('admin.supplier-approvals.index') }}" class="ccc-card-link">Response history <x-icon name="arrow-right" /></a>
    </div>

    <div class="ccc-card-body">
        <ul class="ccc-risk-grid ccc-mb" aria-label="Supplier approval figures">
            @foreach ($figures as $figure)
                <li>
                    <a href="{{ $figure['href'] }}" class="ccc-risk {{ $figure['count'] > 0 ? 'is-' . $figure['tone'] : '' }}">
                        <strong>{{ $figure['count'] }}</strong>
                        <span>{{ $figure['label'] }}</span>
                    </a>
                </li>
            @endforeach
        </ul>

        <div class="ccc-approval-split">
            <div>
                <h3 class="ccc-subheading">Waiting longest</h3>
                @if ($approvals['oldest']->isEmpty())
                    <p class="ccc-muted">No orders are waiting for a supplier.</p>
                @else
                    <ul class="ccc-approval-list">
                        @foreach ($approvals['oldest'] as $order)
                            <li>
                                <div>
                                    <a href="{{ route('purchases.show', $order) }}" class="ccc-cell-title">{{ $order->po_number }}</a>
                                    <span class="ccc-cell-sub">
                                        {{ $order->supplier?->name ?? "—" }} · {{ $order->itemsSummary() }}
                                        @unless ($order->supplier?->account?->is_active)
                                            · <strong>no active login</strong>
                                        @endunless
                                    </span>
                                </div>
                                <span class="ccc-badge is-warning ccc-badge-sm">
                                    <x-icon name="clock" />
                                    {{ $order->purchase_date->isToday() ? 'Today' : $order->purchase_date->diffForHumans(null, true) }}
                                </span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>

            <div>
                <h3 class="ccc-subheading">Latest supplier responses</h3>
                @if ($approvals['recent']->isEmpty())
                    <p class="ccc-muted">No supplier has responded yet.</p>
                @else
                    <ul class="ccc-approval-list">
                        @foreach ($approvals['recent'] as $order)
                            <li>
                                <div>
                                    <a href="{{ route('purchases.show', $order) }}" class="ccc-cell-title">{{ $order->po_number }}</a>
                                    <span class="ccc-cell-sub">
                                        {{ $order->supplier?->name ?? '—' }} · {{ $order->approval_responded_at->format('d M Y, g:i A') }}
                                    </span>
                                    @if ($order->isRejected())
                                        <span class="ccc-cell-sub ccc-cell-reason">“{{ \Illuminate\Support\Str::limit($order->rejection_reason, 70) }}”</span>
                                    @endif
                                </div>
                                <x-approval-badge :purchase="$order" class="ccc-badge-sm" />
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    </div>
</section>
