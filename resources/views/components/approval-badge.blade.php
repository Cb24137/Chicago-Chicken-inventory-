@props(['purchase'])

@php
    // Supplier approval => [badge colour, icon, label]. Separate from the
    // fulfilment status badge (x-status-badge).
    [$tone, $icon, $label, $hint] = match (true) {
        $purchase->approval_status === 'pending' && $purchase->status === 'cancelled'
            => ['neutral', 'close', 'No response needed', 'The order was cancelled before the supplier responded'],
        $purchase->approval_status === 'pending' => ['warning', 'clock', 'Pending', 'Waiting for the supplier to approve or reject'],
        $purchase->approval_status === 'approved' => ['success', 'check-circle', 'Approved', 'Approved by the supplier'],
        $purchase->approval_status === 'rejected' => ['danger', 'close', 'Rejected', 'Rejected by the supplier'],
        default => ['neutral', 'dot', 'Before approval', 'Placed before supplier approval was introduced'],
    };
@endphp

<span {{ $attributes->class(['ccc-badge', 'is-' . $tone]) }} title="{{ $hint }}">
    <x-icon :name="$icon" />
    {{ $label }}
</span>
