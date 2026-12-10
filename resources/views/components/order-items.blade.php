@props([
    'purchase',
    'limit' => null,      // show at most this many lines, then "+ N more"
    'prices' => false,    // also show each line's unit price
])

@php
    $items = $purchase->items;
    $shown = $limit ? $items->take($limit) : $items;
@endphp

{{-- An order's items, e.g. "Chicken Breast — 2 kg" --}}
<ul {{ $attributes->class(['ccc-item-lines']) }}>
    @foreach ($shown as $line)
        <li>
            <strong>{{ $line->item_name }}</strong>
            <span>— {{ $line->quantityLabel() }}@if ($prices && $line->unit_price !== null) @ RM {{ number_format((float) $line->unit_price, 2) }}@endif</span>
        </li>
    @endforeach
    @if ($limit && $items->count() > $limit)
        <li><span>+ {{ $items->count() - $limit }} more {{ \Illuminate\Support\Str::plural('item', $items->count() - $limit) }}</span></li>
    @endif
</ul>
