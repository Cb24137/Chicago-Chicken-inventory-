@extends('layouts.app')

@section('title', 'Assign Inventory')

@section('content')
    @php
        $qty = fn ($value, $unit) => \App\Models\StorageAssignment::formatQuantity($value, $unit);
        $selectedItemId = (int) \App\Support\OldInput::get('inventory_item_id', $selectedItem?->id);
        $selectedLocationId = (int) \App\Support\OldInput::get('storage_location_id', $selectedLocationId);
        $currentItem = $items->firstWhere('id', $selectedItemId);

        // Data for the live hints in storage-forms.js
        $formData = [
            'items' => $items->mapWithKeys(fn ($item) => [$item->id => [
                'name' => $item->item_name,
                'unit' => $item->unit,
                'stock' => (float) $item->quantity,
                'assigned' => $item->assignedQuantity(),
                'available' => $item->unassignedQuantity(),
            ]]),
            'locations' => $locations->mapWithKeys(fn ($location) => [$location->id => $location->name]),
            'existing' => $existing,
        ];
    @endphp

    <x-page-header
        eyebrow="Food Storage & Inventory Location"
        title="Assign Inventory"
        description="Record which storage location keeps an inventory item's stock. This does not add stock; it records where existing stock is kept."
        :back="url()->previous() !== url()->current() ? url()->previous() : route('storage.assignments.index')"
        back-label="Back" />

    @include('storage._styles')

    @if ($locations->isEmpty())
        <div class="ccc-alert is-warning" role="alert">
            <x-icon name="alert" />
            <div class="ccc-alert-content">There are no active storage locations. Activate or add a location before assigning inventory.</div>
        </div>
    @endif

    <form method="POST" action="{{ route('storage.assignments.store') }}" class="ccc-card ccc-form-card" data-assign-form>
        @csrf
        <input type="hidden" name="request_token" value="{{ \App\Support\OldInput::get('request_token', $token) }}">
        <script type="application/json" data-form-data>@json($formData)</script>

        <div class="ccc-form-section">
            <h2 class="ccc-form-section-title">Assignment details</h2>
            <p class="ccc-form-section-text">Items come from Food &amp; Beverage Inventory. Only active storage locations are listed.</p>

            <div class="ccc-form-grid">
                <div class="ccc-field is-full">
                    <label for="inventory_item_id" class="ccc-label">Inventory item <span class="ccc-required">*</span></label>
                    <select id="inventory_item_id" name="inventory_item_id" required
                            class="ccc-input @error('inventory_item_id') is-invalid @enderror">
                        <option value="">Select an inventory item</option>
                        @foreach ($items as $item)
                            <option value="{{ $item->id }}" @selected($selectedItemId === $item->id)>
                                {{ $item->item_name }} — {{ $qty($item->unassignedQuantity(), $item->unit) }} unassigned of {{ $qty($item->quantity, $item->unit) }}
                            </option>
                        @endforeach
                    </select>
                    <x-field-error name="inventory_item_id" />
                    <p class="ccc-help" data-available-hint>
                        @if ($currentItem)
                            Available to assign: {{ $qty($currentItem->unassignedQuantity(), $currentItem->unit) }}
                            (stock {{ $qty($currentItem->quantity, $currentItem->unit) }}, already assigned {{ $qty($currentItem->assignedQuantity(), $currentItem->unit) }}).
                        @else
                            Choose an item to see how much of its stock is not yet assigned.
                        @endif
                    </p>
                </div>

                <div class="ccc-field">
                    <label for="storage_location_id" class="ccc-label">Storage location <span class="ccc-required">*</span></label>
                    <select id="storage_location_id" name="storage_location_id" required
                            class="ccc-input @error('storage_location_id') is-invalid @enderror">
                        <option value="">Select a storage location</option>
                        @foreach ($locations as $location)
                            <option value="{{ $location->id }}" @selected($selectedLocationId === $location->id)>{{ $location->name }} ({{ $location->type }})</option>
                        @endforeach
                    </select>
                    <x-field-error name="storage_location_id" />
                </div>

                <div class="ccc-field">
                    <label for="quantity" class="ccc-label">Quantity <span class="ccc-required">*</span></label>
                    <div class="ccc-input-group is-suffix">
                        <input type="number" id="quantity" name="quantity" min="0.01" step="0.01" required
                               value="{{ \App\Support\OldInput::get('quantity', $prefillQuantity !== null && $currentItem ? min($prefillQuantity, $currentItem->unassignedQuantity()) ?: null : null) }}"
                               placeholder="e.g. 20"
                               class="ccc-input @error('quantity') is-invalid @enderror">
                        <span class="ccc-input-addon" data-unit-label>{{ $currentItem?->unit ?? 'unit' }}</span>
                    </div>
                    <x-field-error name="quantity" />
                    <p class="ccc-help">Unit of measurement is taken from the inventory item.</p>
                </div>

                <div class="ccc-field is-full" data-existing-wrap @unless (\App\Support\OldInput::get('add_to_existing') || $errors->has('storage_location_id')) hidden @endunless>
                    <label class="ccc-check">
                        <input type="checkbox" name="add_to_existing" value="1" @checked(\App\Support\OldInput::get('add_to_existing'))>
                        <span>
                            <strong>Add to the existing quantity</strong>
                            <span class="ccc-cell-sub" data-existing-text>This item is already stored in the chosen location. Tick to combine the quantities into one assignment.</span>
                        </span>
                    </label>
                </div>

                <div class="ccc-field">
                    <span class="ccc-label" id="assignment-date-label">Assignment date</span>
                    <div class="ccc-static-field" aria-labelledby="assignment-date-label">
                        <x-icon name="calendar" />
                        <span>{{ now()->format('d M Y') }}</span>
                        <span class="ccc-static-note">Recorded automatically</span>
                    </div>
                </div>

                <div class="ccc-field is-full">
                    <label for="notes" class="ccc-label">Notes <span class="ccc-optional">(optional)</span></label>
                    <textarea id="notes" name="notes" rows="2" maxlength="500"
                              placeholder="e.g. Top shelf, delivered with PO-0012"
                              class="ccc-input @error('notes') is-invalid @enderror">{{ \App\Support\OldInput::get('notes') }}</textarea>
                    <x-field-error name="notes" />
                </div>
            </div>
        </div>

        <div class="ccc-form-actions">
            <button type="submit" class="ccc-btn ccc-btn-primary" data-submit-once @disabled($locations->isEmpty())>
                <x-icon name="check" /> Assign Inventory
            </button>
            <a href="{{ route('storage.assignments.index') }}" class="ccc-btn ccc-btn-secondary">Cancel</a>
        </div>
    </form>
@endsection

@push('scripts')
    <script src="{{ asset('js/storage-forms.js') }}?v={{ filemtime(public_path('js/storage-forms.js')) }}" defer></script>
@endpush
