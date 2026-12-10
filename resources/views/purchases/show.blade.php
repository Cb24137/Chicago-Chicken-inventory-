@extends('layouts.app')

@section('title', $purchase->po_number)

@section('content')
    @php
        $supplier = $purchase->supplier;
        $items = $purchase->items;
        $money = fn ($value) => 'RM ' . number_format((float) $value, 2);
        $expiryDays = (int) config('inventory.expiry_alert_days');
        $daysLeft = $purchase->daysUntilExpiry();

        // What receiving the order will add to each inventory item's stock
        $stockPreview = $items->map(function ($line) {
            $item = $line->inventoryItem;
            $quantity = $item ? \App\Models\Purchase::convertToInventoryUnit((float) $line->quantity, $line->unit, $item->unit) : null;

            return $quantity === null ? null : "{$quantity} {$item->unit} {$item->item_name}";
        })->filter();
    @endphp

    <x-page-header
        eyebrow="Purchase Order"
        :title="$purchase->po_number"
        :description="$items->count() . ' ' . \Illuminate\Support\Str::plural('item', $items->count()) . ' from ' . ($supplier?->name ?? 'unknown supplier') . ', ordered on ' . $purchase->purchase_date->format('d M Y') . '.'"
        :back="route('purchases.index')"
        back-label="Back to purchase orders">
        <x-slot:actions>
            @if ($purchase->canBeMarkedOrdered())
                <form method="POST"
                      action="{{ route('purchases.ordered', $purchase) }}"
                      class="ccc-inline-form"
                      data-confirm="Mark {{ $purchase->po_number }} as ordered (placed with {{ $supplier?->name ?? 'the supplier' }})?">
                    @csrf
                    @method('PATCH')
                    <button type="submit" class="ccc-btn ccc-btn-secondary">
                        <x-icon name="purchase" /> Mark as Ordered
                    </button>
                </form>
            @endif

            @if ($purchase->canBeReceived())
                <a href="#receive" class="ccc-btn ccc-btn-success">
                    <x-icon name="receive" /> Mark as Received
                </a>
            @endif

            <a href="{{ route('purchases.edit', $purchase) }}" class="ccc-btn ccc-btn-secondary">
                <x-icon name="edit" /> Edit
            </a>

            @if ($purchase->canBeCancelled())
                <form method="POST"
                      action="{{ route('purchases.cancel', $purchase) }}"
                      class="ccc-inline-form"
                      data-confirm="Cancel purchase order {{ $purchase->po_number }}?{{ $purchase->isAwaitingApproval() ? ' The supplier will be told no response is needed.' : '' }}">
                    @csrf
                    @method('PATCH')
                    <button type="submit" class="ccc-btn ccc-btn-soft">
                        <x-icon name="close" /> Cancel Order
                    </button>
                </form>
            @endif

            @unless ($purchase->hasAddedStock())
                <form method="POST"
                      action="{{ route('purchases.destroy', $purchase) }}"
                      class="ccc-inline-form"
                      data-confirm="Delete purchase order {{ $purchase->po_number }}? This cannot be undone.">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="ccc-btn ccc-btn-danger">
                        <x-icon name="trash" /> Delete
                    </button>
                </form>
            @endunless
        </x-slot:actions>
    </x-page-header>

    <div class="ccc-grid-2">
        <div class="ccc-stack">
            <section class="ccc-card" aria-labelledby="order-details-title">
                <div class="ccc-card-header" style="padding-bottom: 14px;">
                    <h2 id="order-details-title" class="ccc-card-title">
                        <x-icon name="purchase" /> Order details
                    </h2>
                    <div class="ccc-badge-row">
                        <x-status-badge :status="$purchase->status" />
                        <x-approval-badge :purchase="$purchase" />
                    </div>
                </div>

                <dl class="ccc-details">
                    <div>
                        <dt>Purchase order number</dt>
                        <dd>{{ $purchase->po_number }}</dd>
                    </div>
                    <div>
                        <dt>Purchase date</dt>
                        <dd>{{ $purchase->purchase_date->format('d M Y') }}</dd>
                    </div>
                    <div>
                        <dt>Supplier</dt>
                        <dd>{{ $supplier?->name ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt>Grand total</dt>
                        <dd style="font-size: 20px;">{{ $purchase->isPriced() ? $money($purchase->total_cost) : 'Not priced' }}</dd>
                    </div>
                    <div>
                        <dt>Received on</dt>
                        <dd>{{ $purchase->received_at?->format('d M Y') ?? 'Not received yet' }}</dd>
                    </div>
                    <div>
                        <dt>Expiry date</dt>
                        <dd>
                            @if ($purchase->expiry_date)
                                {{ $purchase->expiry_date->format('d M Y') }}
                                @if ($purchase->status === 'received' && $daysLeft < 0)
                                    <span class="ccc-badge is-danger ccc-badge-sm"><x-icon name="expiry" /> Expired</span>
                                @elseif ($purchase->status === 'received' && $daysLeft <= $expiryDays)
                                    <span class="ccc-badge is-warning ccc-badge-sm">
                                        <x-icon name="expiry" />
                                        {{ $daysLeft === 0 ? 'Expires today' : 'Expires in ' . $daysLeft . ' ' . \Illuminate\Support\Str::plural('day', $daysLeft) }}
                                    </span>
                                @endif
                            @else
                                Not recorded
                            @endif
                        </dd>
                    </div>
                    <div class="is-full">
                        <dt>Notes</dt>
                        <dd class="is-plain">{{ $purchase->notes ?: 'No notes added.' }}</dd>
                    </div>
                </dl>
            </section>

            {{-- Every item on the order, with the prices it was ordered at --}}
            <section class="ccc-card ccc-card-clip" aria-labelledby="order-items-title">
                <div class="ccc-card-header">
                    <div>
                        <h2 id="order-items-title" class="ccc-card-title">
                            <x-icon name="inventory" /> Ordered items
                        </h2>
                        <p class="ccc-card-subtitle">Prices are fixed at the time of ordering</p>
                    </div>
                </div>

                <div class="ccc-table-wrap">
                    <table class="ccc-table is-compact">
                        <thead>
                            <tr>
                                <th scope="col">Item</th>
                                <th scope="col" class="is-num">Quantity</th>
                                <th scope="col">Unit</th>
                                <th scope="col" class="is-num">Unit price (RM)</th>
                                <th scope="col" class="is-num">Subtotal (RM)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($items as $line)
                                <tr>
                                    <td>
                                        @if ($line->inventoryItem)
                                            <a href="{{ route('inventory.show', $line->inventory_item_id) }}" class="ccc-cell-title">{{ $line->item_name }}</a>
                                        @else
                                            <span class="ccc-cell-title">{{ $line->item_name }}</span>
                                            <span class="ccc-cell-sub">Not linked to inventory</span>
                                        @endif
                                        @if ($line->stock_added_quantity !== null)
                                            <span class="ccc-cell-sub">+{{ (float) $line->stock_added_quantity }} {{ $line->inventoryItem?->unit }} added to stock</span>
                                            {{-- Module 3: put the received stock away (does not add stock again) --}}
                                            @if ($line->inventoryItem)
                                                <a href="{{ route('storage.assignments.create', ['inventory_item_id' => $line->inventory_item_id, 'quantity' => (float) $line->stock_added_quantity]) }}"
                                                   class="ccc-text-link ccc-cell-sub">
                                                    Assign to storage
                                                </a>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="is-num">{{ (float) $line->quantity }}</td>
                                    <td>{{ \App\Models\Purchase::unitShort($line->unit) }}</td>
                                    <td class="is-num">{{ $line->unit_price !== null ? number_format((float) $line->unit_price, 2) : '—' }}</td>
                                    <td class="is-num"><strong>{{ $line->subtotal !== null ? number_format((float) $line->subtotal, 2) : '—' }}</strong></td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="ccc-items-total">
                                <td colspan="4">Grand total</td>
                                <td class="is-num">{{ $purchase->isPriced() ? $money($purchase->total_cost) : '—' }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </section>
        </div>

        <div class="ccc-stack">
            {{-- Supplier approval: decided by the supplier in the supplier portal, never by staff --}}
            <section id="approval" class="ccc-card" aria-labelledby="approval-title">
                <div class="ccc-card-header">
                    <h2 id="approval-title" class="ccc-card-title">
                        <x-icon name="check-circle" /> Supplier approval
                    </h2>
                    <x-approval-badge :purchase="$purchase" />
                </div>

                <div class="ccc-card-body">
                    @if ($purchase->isAwaitingApproval())
                        <p class="ccc-muted ccc-mb-0">
                            Waiting for {{ $supplier?->name ?? 'the supplier' }} to approve or reject this order.
                            @if (! $supplier?->account)
                                <strong>This supplier has no portal account yet</strong>, so they cannot respond until an administrator creates one.
                            @elseif (! $supplier->account->is_active)
                                <strong>The supplier's portal account is disabled</strong>, so they cannot respond until it is enabled.
                            @endif
                        </p>
                    @elseif ($purchase->isApproved())
                        <p class="ccc-muted ccc-mb-0">
                            Approved by {{ $purchase->approvalResponder?->name ?? 'the supplier' }}
                            on {{ $purchase->approval_responded_at->format('d M Y, g:i A') }}.
                            The supplier and items are now locked.
                        </p>
                    @elseif ($purchase->isRejected())
                        <div class="ccc-alert is-error ccc-mb">
                            <x-icon name="close" />
                            <div class="ccc-alert-content">
                                <strong>Rejection reason:</strong> {{ $purchase->rejection_reason }}
                            </div>
                        </div>
                        <p class="ccc-muted ccc-mb">
                            Rejected by {{ $purchase->approvalResponder?->name ?? 'the supplier' }}
                            on {{ $purchase->approval_responded_at->format('d M Y, g:i A') }}.
                            Edit the order to send it back to the supplier, or cancel it.
                        </p>
                        <a href="{{ route('purchases.edit', $purchase) }}" class="ccc-btn ccc-btn-secondary ccc-btn-sm">
                            <x-icon name="edit" /> Revise and resubmit
                        </a>
                    @elseif ($purchase->approval_status === 'pending' && $purchase->status === 'cancelled')
                        <p class="ccc-muted ccc-mb-0">The order was cancelled before the supplier responded.</p>
                    @elseif ($purchase->approval_status === 'pending')
                        {{-- Older records only: ordered or received before approval was required --}}
                        <p class="ccc-muted ccc-mb-0">The supplier did not respond before this order was {{ strtolower($purchase->statusLabel()) }}. It can no longer be approved or rejected.</p>
                    @else
                        <p class="ccc-muted ccc-mb-0">This order was placed before supplier approval was introduced.</p>
                    @endif
                </div>
            </section>

            <section id="receive" class="ccc-card" aria-labelledby="receiving-title">
                <div class="ccc-card-header">
                    <h2 id="receiving-title" class="ccc-card-title">
                        <x-icon name="receive" /> Receiving &amp; stock
                    </h2>
                </div>

                <div class="ccc-card-body">
                    @if ($purchase->canBeReceived())
                        <form method="POST"
                              action="{{ route('purchases.receive', $purchase) }}"
                              data-confirm="Confirm that the goods for {{ $purchase->po_number }} have been received?{{ $stockPreview->isNotEmpty() ? ' Stock will be added: ' . $stockPreview->implode(', ') . '.' : '' }}">
                            @csrf
                            @method('PATCH')

                            @if ($stockPreview->isNotEmpty())
                                <p class="ccc-muted ccc-mb-0">When the goods arrive, select <strong>Mark as Received</strong>. This stock will be added:</p>
                                <ul class="ccc-item-lines ccc-receive-list">
                                    @foreach ($items as $line)
                                        @if ($line->inventoryItem)
                                            <li>
                                                <strong>+{{ \App\Models\Purchase::convertToInventoryUnit((float) $line->quantity, $line->unit, $line->inventoryItem->unit) ?? '?' }} {{ $line->inventoryItem->unit }}</strong>
                                                {{ $line->inventoryItem->item_name }}
                                                <span>(now {{ (float) $line->inventoryItem->quantity }} {{ $line->inventoryItem->unit }})</span>
                                            </li>
                                        @endif
                                    @endforeach
                                </ul>
                            @else
                                <p class="ccc-muted ccc-mb">
                                    None of this order's items are linked to inventory, so marking it as received will not change stock levels.
                                </p>
                            @endif

                            <div class="ccc-field ccc-mb">
                                <label for="receive_expiry_date" class="ccc-label">
                                    Expiry date of this delivery <span class="ccc-optional">(optional)</span>
                                </label>
                                <input type="date" id="receive_expiry_date" name="expiry_date"
                                       value="{{ old('expiry_date', $purchase->expiry_date?->format('Y-m-d')) }}"
                                       class="ccc-input @error('expiry_date') is-invalid @enderror">
                                <x-field-error name="expiry_date" />
                                <p class="ccc-help">The earliest expiry date in the delivery. Everyone is alerted {{ $expiryDays }} days before it.</p>
                            </div>

                            <button type="submit" class="ccc-btn ccc-btn-success">
                                <x-icon name="receive" /> Mark as Received
                            </button>
                        </form>
                    @elseif ($purchase->hasAddedStock())
                        <div class="ccc-alert is-success ccc-mb-0">
                            <x-icon name="check-circle" />
                            <div class="ccc-alert-content">
                                Received into stock on {{ $purchase->stock_added_at->format('d M Y, g:i A') }}.
                                The quantity added for each item is shown in the item list.
                            </div>
                        </div>
                    @elseif ($purchase->status === 'received')
                        <div class="ccc-alert is-info ccc-mb-0">
                            <x-icon name="info" />
                            <div class="ccc-alert-content">
                                Received{{ $purchase->received_at ? ' on ' . $purchase->received_at->format('d M Y') : '' }}.
                                Its items are not linked to inventory, so stock levels were not changed.
                            </div>
                        </div>
                    @elseif ($purchase->status === 'cancelled')
                        <div class="ccc-alert is-warning ccc-mb-0">
                            <x-icon name="alert" />
                            <div class="ccc-alert-content">This order was cancelled. No stock will be added.</div>
                        </div>
                    @elseif ($purchase->isRejected())
                        <div class="ccc-alert is-warning ccc-mb-0">
                            <x-icon name="alert" />
                            <div class="ccc-alert-content">The supplier rejected this order, so it cannot be received. Revise and resubmit it, or cancel it.</div>
                        </div>
                    @elseif ($purchase->approval_status === 'pending')
                        <div class="ccc-alert is-info ccc-mb-0">
                            <x-icon name="info" />
                            <div class="ccc-alert-content">Waiting for {{ $supplier?->name ?? 'the supplier' }} to approve this order. It can be marked as ordered or received once the supplier approves it.</div>
                        </div>
                    @endif

                    {{-- A received delivery's expiry date can still be corrected --}}
                    @if ($purchase->status === 'received')
                        <form method="POST" action="{{ route('purchases.expiry', $purchase) }}" class="ccc-expiry-form">
                            @csrf
                            @method('PATCH')
                            <div class="ccc-field">
                                <label for="delivery_expiry_date" class="ccc-label">
                                    Expiry date of this delivery <span class="ccc-optional">(optional)</span>
                                </label>
                                <div class="ccc-expiry-row">
                                    <input type="date" id="delivery_expiry_date" name="expiry_date"
                                           value="{{ old('expiry_date', $purchase->expiry_date?->format('Y-m-d')) }}"
                                           class="ccc-input @error('expiry_date') is-invalid @enderror">
                                    <button type="submit" class="ccc-btn ccc-btn-secondary">
                                        <x-icon name="check" /> Save
                                    </button>
                                </div>
                                <x-field-error name="expiry_date" />
                                <p class="ccc-help">Everyone is alerted {{ $expiryDays }} days before this date.</p>
                            </div>
                        </form>
                    @endif
                </div>
            </section>

            @if ($supplier)
                <section class="ccc-card" aria-labelledby="supplier-contact-title">
                    <div class="ccc-card-header">
                        <h2 id="supplier-contact-title" class="ccc-card-title">
                            <x-icon name="supplier" /> Supplier contact
                        </h2>
                        <a href="{{ route('suppliers.show', $supplier) }}" class="ccc-card-link">
                            View supplier <x-icon name="arrow-right" />
                        </a>
                    </div>

                    <dl class="ccc-details" style="margin-top: 12px;">
                        <div class="is-full">
                            <dt>Name</dt>
                            <dd>{{ $supplier->name }}</dd>
                        </div>
                        <div class="is-full">
                            <dt>Phone</dt>
                            <dd>{{ $supplier->phone ?: '—' }}</dd>
                        </div>
                        <div class="is-full">
                            <dt>Email</dt>
                            <dd>{{ $supplier->email ?: '—' }}</dd>
                        </div>
                        <div class="is-full">
                            <dt>Address</dt>
                            <dd class="is-plain">{{ $supplier->address ?: '—' }}</dd>
                        </div>
                    </dl>
                </section>
            @endif
        </div>
    </div>
@endsection
