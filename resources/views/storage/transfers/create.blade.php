@extends('layouts.app')

@section('title', 'Transfer Inventory')

@section('content')
    @php
        $selectedItemId = (int) \App\Support\OldInput::get('inventory_item_id', $selectedItemId);
        $selectedFromId = (int) \App\Support\OldInput::get('from_location_id', $selectedFromId);
        $selectedToId = (int) \App\Support\OldInput::get('to_location_id');
        $currentItem = $items->firstWhere('id', $selectedItemId);

        // Data for the live "after the transfer" preview in storage-forms.js
        $formData = [
            'items' => $items->mapWithKeys(fn ($item) => [$item->id => [
                'name' => $item->item_name,
                'unit' => $item->unit,
                'stock' => (float) $item->quantity,
            ]]),
            'sources' => $sources,
            'destinations' => $destinations->mapWithKeys(fn ($location) => [$location->id => $location->name]),
        ];
    @endphp

    <x-page-header
        eyebrow="Food Storage & Inventory Location"
        title="Transfer Inventory"
        description="Move stock from one storage location to another. The item's total stock in Module 1 stays the same."
        :back="url()->previous() !== url()->current() ? url()->previous() : route('storage.transfers.index')"
        back-label="Back" />

    @include('storage._styles')

    @if ($items->isEmpty())
        <div class="ccc-alert is-info" role="note">
            <x-icon name="info" />
            <div class="ccc-alert-content">
                No inventory is assigned to a storage location yet, so there is nothing to transfer.
                <a href="{{ route('storage.assignments.create') }}" class="ccc-text-link">Assign inventory first</a>.
            </div>
        </div>
    @endif

    <form method="POST" action="{{ route('storage.transfers.store') }}" class="ccc-card ccc-form-card" data-transfer-form>
        @csrf
        <input type="hidden" name="request_token" value="{{ \App\Support\OldInput::get('request_token', $token) }}">
        <script type="application/json" data-form-data>@json($formData)</script>

        <div class="ccc-form-section">
            <h2 class="ccc-form-section-title">Transfer details</h2>
            <p class="ccc-form-section-text">Stock can be moved out of any location, but only into active locations.</p>

            <div class="ccc-form-grid">
                <div class="ccc-field is-full">
                    <label for="inventory_item_id" class="ccc-label">Inventory item <span class="ccc-required">*</span></label>
                    <select id="inventory_item_id" name="inventory_item_id" required
                            class="ccc-input @error('inventory_item_id') is-invalid @enderror">
                        <option value="">Select an item kept in storage</option>
                        @foreach ($items as $item)
                            <option value="{{ $item->id }}" @selected($selectedItemId === $item->id)>{{ $item->item_name }} ({{ $item->unit }})</option>
                        @endforeach
                    </select>
                    <x-field-error name="inventory_item_id" />
                </div>

                <div class="ccc-field">
                    <label for="from_location_id" class="ccc-label">Current storage location <span class="ccc-required">*</span></label>
                    <select id="from_location_id" name="from_location_id" required
                            class="ccc-input @error('from_location_id') is-invalid @enderror">
                        <option value="">Select where the stock is now</option>
                        {{-- Without JavaScript every location with stock is listed; the server checks the item is there --}}
                        @foreach ($sourceLocations as $location)
                            <option value="{{ $location->id }}" @selected($selectedFromId === $location->id)>{{ $location->name }}{{ $location->is_active ? '' : ' (inactive)' }}</option>
                        @endforeach
                    </select>
                    <x-field-error name="from_location_id" />
                    <p class="ccc-help" data-source-hint>Only locations holding the chosen item are listed.</p>
                </div>

                <div class="ccc-field">
                    <label for="to_location_id" class="ccc-label">Destination storage location <span class="ccc-required">*</span></label>
                    <select id="to_location_id" name="to_location_id" required
                            class="ccc-input @error('to_location_id') is-invalid @enderror">
                        <option value="">Select the destination</option>
                        @foreach ($destinations as $location)
                            <option value="{{ $location->id }}" @selected($selectedToId === $location->id)>{{ $location->name }} ({{ $location->type }})</option>
                        @endforeach
                    </select>
                    <x-field-error name="to_location_id" />
                    <p class="ccc-help">Inactive locations are not listed.</p>
                </div>

                <div class="ccc-field">
                    <label for="quantity" class="ccc-label">Transfer quantity <span class="ccc-required">*</span></label>
                    <div class="ccc-input-group is-suffix">
                        <input type="number" id="quantity" name="quantity" min="0.01" step="0.01" required
                               value="{{ \App\Support\OldInput::get('quantity') }}"
                               placeholder="e.g. 5"
                               class="ccc-input @error('quantity') is-invalid @enderror">
                        <span class="ccc-input-addon" data-unit-label>{{ $currentItem?->unit ?? 'unit' }}</span>
                    </div>
                    <x-field-error name="quantity" />
                </div>

                <div class="ccc-field">
                    <span class="ccc-label" id="transfer-date-label">Transfer date</span>
                    <div class="ccc-static-field" aria-labelledby="transfer-date-label">
                        <x-icon name="calendar" />
                        <span>{{ now()->format('d M Y') }}</span>
                        <span class="ccc-static-note">Recorded automatically</span>
                    </div>
                </div>

                <div class="ccc-field is-full">
                    <label for="reason" class="ccc-label">Transfer reason <span class="ccc-optional">(optional)</span></label>
                    <textarea id="reason" name="reason" rows="2" maxlength="500"
                              placeholder="e.g. Freezer A being defrosted"
                              class="ccc-input @error('reason') is-invalid @enderror">{{ \App\Support\OldInput::get('reason') }}</textarea>
                    <x-field-error name="reason" />
                </div>

                <div class="ccc-field is-full" data-transfer-preview hidden>
                    <div class="ccc-preview" aria-live="polite"></div>
                </div>
            </div>
        </div>

        <div class="ccc-form-actions">
            <button type="submit" class="ccc-btn ccc-btn-primary" data-submit-once @disabled($items->isEmpty())>
                <x-icon name="arrow-right" /> Transfer Inventory
            </button>
            <a href="{{ route('storage.transfers.index') }}" class="ccc-btn ccc-btn-secondary">Cancel</a>
        </div>
    </form>
@endsection

@push('scripts')
    <script src="{{ asset('js/storage-forms.js') }}?v={{ filemtime(public_path('js/storage-forms.js')) }}" defer></script>
@endpush
