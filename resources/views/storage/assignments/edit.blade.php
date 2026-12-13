@extends('layouts.app')

@section('title', 'Edit Assigned Quantity')

@section('content')
    @php
        $qty = fn ($value) => \App\Models\StorageAssignment::formatQuantity($value, $item->unit);
    @endphp

    <x-page-header
        eyebrow="Inventory Assignments"
        title="Edit Assigned Quantity"
        :description="'Change how much ' . $item->item_name . ' is recorded in ' . $location->name . ', for example after a physical count.'"
        :back="route('storage-locations.show', $location)"
        back-label="Back to {{ $location->name }}" />

    @include('storage._styles')

    <form method="POST" action="{{ route('storage.assignments.update', $assignment) }}" class="ccc-card ccc-form-card">
        @csrf
        @method('PUT')
        <input type="hidden" name="request_token" value="{{ \App\Support\OldInput::get('request_token', $token) }}">

        <dl class="ccc-storage-figures">
            <div>
                <dt>Recorded here now</dt>
                <dd>{{ $qty($assignment->quantity) }}</dd>
            </div>
            <div>
                <dt>In other locations</dt>
                <dd>{{ $qty($elsewhere) }}</dd>
            </div>
            <div>
                <dt>Total stock (Module 1)</dt>
                <dd>{{ $qty($item->quantity) }}</dd>
            </div>
        </dl>

        <div class="ccc-form-section">
            <h2 class="ccc-form-section-title">New quantity</h2>
            <p class="ccc-form-section-text">
                The total stock in Module 1 does not change. Enter 0 to remove {{ $item->item_name }} from {{ $location->name }}.
                @if ($location->is_active)
                    At most {{ $qty($maximum) }} can be recorded here.
                @else
                    {{ $location->name }} is inactive, so the quantity can only be lowered.
                @endif
            </p>

            <div class="ccc-form-grid">
                <div class="ccc-field">
                    <label for="quantity" class="ccc-label">Quantity in {{ $location->name }} <span class="ccc-required">*</span></label>
                    <div class="ccc-input-group is-suffix">
                        <input type="number" id="quantity" name="quantity" min="0" max="{{ $maximum }}" step="{{ $item->unit === 'pcs' ? 1 : 0.01 }}" required
                               value="{{ \App\Support\OldInput::get('quantity', (float) $assignment->quantity) }}"
                               class="ccc-input @error('quantity') is-invalid @enderror">
                        <span class="ccc-input-addon">{{ $item->unit }}</span>
                    </div>
                    <x-field-error name="quantity" />
                </div>

                <div class="ccc-field is-full">
                    <label for="reason" class="ccc-label">Reason for the change <span class="ccc-required">*</span></label>
                    <textarea id="reason" name="reason" rows="2" maxlength="500" required
                              placeholder="e.g. Physical count on {{ now()->format('d M') }}"
                              class="ccc-input @error('reason') is-invalid @enderror">{{ \App\Support\OldInput::get('reason') }}</textarea>
                    <x-field-error name="reason" />
                    <p class="ccc-help">Saved in the storage activity history with your name.</p>
                </div>
            </div>
        </div>

        <div class="ccc-form-actions">
            <button type="submit" class="ccc-btn ccc-btn-primary" data-submit-once>
                <x-icon name="check" /> Save Quantity
            </button>
            <a href="{{ route('storage-locations.show', $location) }}" class="ccc-btn ccc-btn-secondary">Cancel</a>
        </div>
    </form>
@endsection

@push('scripts')
    <script src="{{ asset('js/storage-forms.js') }}?v={{ filemtime(public_path('js/storage-forms.js')) }}" defer></script>
@endpush
