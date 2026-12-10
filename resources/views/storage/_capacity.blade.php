{{-- Capacity meter for one location ($usage: App\Support\CapacityUsage) --}}
@php
    $meterTone = match ($usage->status) {
        \App\Support\CapacityUsage::OVER => 'is-critical',
        \App\Support\CapacityUsage::WARNING => '',
        default => 'is-good',
    };
@endphp

@if ($usage->isMeasurable())
    <div class="ccc-capacity">
        <div class="ccc-meter {{ $meterTone }}" role="img" aria-label="{{ $usage->label() }}">
            <span style="width: {{ $usage->meterPercent() }}%"></span>
        </div>
        <span class="ccc-capacity-text">
            <strong>{{ rtrim(rtrim(number_format($usage->percent, 1), '0'), '.') }}%</strong>
            · {{ \App\Models\StorageAssignment::formatQuantity($usage->used, $usage->unit) }} of {{ \App\Models\StorageAssignment::formatQuantity($usage->capacity, $usage->unit) }}
            @if ($usage->needsAttention())
                <br><span class="ccc-badge is-{{ $usage->status === \App\Support\CapacityUsage::OVER ? 'danger' : 'warning' }} ccc-badge-sm">{{ $usage->statusLabel() }}</span>
            @endif
        </span>
    </div>
@elseif ($usage->status === \App\Support\CapacityUsage::MIXED)
    <span class="ccc-capacity-text" title="Capacity is recorded in {{ $usage->unit }}, but this location also holds items measured in other units.">
        <strong>{{ \App\Models\StorageAssignment::formatQuantity($usage->capacity, $usage->unit) }}</strong> capacity<br>
        Usage unavailable (mixed units)
    </span>
@else
    <span class="ccc-muted">Not set</span>
@endif
