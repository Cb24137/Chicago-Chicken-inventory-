{{-- Shared waste record form (create + edit) --}}
@php $inventoryItems = $inventoryItems ?? collect(); @endphp

<form method="POST" action="{{ $action }}" class="ccc-card ccc-form-card" data-waste-form>
    @csrf
    @if ($method !== 'POST')
        @method($method)
    @endif

    <div class="ccc-form-section">
        <h2 class="ccc-form-section-title">Wasted item</h2>
        <p class="ccc-form-section-text">What was thrown away, how much, and why.</p>

        <div class="ccc-form-grid is-three">
            <div class="ccc-field is-full">
                <label for="item_name" class="ccc-label">Item name <span class="ccc-required">*</span></label>
                <input type="text" id="item_name" name="item_name" maxlength="255" required
                       list="waste-item-suggestions" autocomplete="off"
                       value="{{ old('item_name', $wasteExpiryRecord->item_name) }}"
                       placeholder="e.g. Chicken Breast"
                       class="ccc-input @error('item_name') is-invalid @enderror">
                {{-- U2: inventory item names are suggested while typing, and
                     choosing one fills in that item's unit --}}
                <datalist id="waste-item-suggestions">
                    @foreach ($inventoryItems as $inventoryItem)
                        <option value="{{ $inventoryItem->item_name }}" data-unit="{{ $inventoryItem->unit }}"></option>
                    @endforeach
                </datalist>
                <p class="ccc-help" data-item-hint>
                    Start typing to pick an inventory item, or enter any other item name.
                </p>
                <x-field-error name="item_name" />
            </div>

            <div class="ccc-field">
                <label for="quantity" class="ccc-label">Quantity <span class="ccc-required">*</span></label>
                <input type="number" id="quantity" name="quantity" min="0.01" step="0.01"
                       max="{{ config('waste.max_quantity') }}" required
                       value="{{ old('quantity', $wasteExpiryRecord->quantity) }}"
                       class="ccc-input @error('quantity') is-invalid @enderror">
                <x-field-error name="quantity" />
            </div>

            <div class="ccc-field">
                <label for="unit" class="ccc-label">Unit <span class="ccc-required">*</span></label>
                {{-- data-suggested: the unit was pre-selected from this user's
                     last record, so an inventory item's own unit may replace it --}}
                <select id="unit" name="unit" required
                        data-suggested="{{ ($unitSuggested ?? false) && ! old('unit') ? '1' : '0' }}"
                        class="ccc-input @error('unit') is-invalid @enderror">
                    <option value="">Select a unit</option>
                    @foreach (config('waste.units') as $unit)
                        <option value="{{ $unit }}" @selected(old('unit', $wasteExpiryRecord->unit) === $unit)>{{ ucfirst($unit) }}</option>
                    @endforeach
                </select>
                <x-field-error name="unit" />
            </div>

            <div class="ccc-field">
                <label for="reason" class="ccc-label">Waste reason <span class="ccc-required">*</span></label>
                <x-waste-reason-select :selected="old('reason', $wasteExpiryRecord->reason)" required
                                       :class="$errors->has('reason') ? 'is-invalid' : ''" />
                <x-field-error name="reason" />
            </div>
        </div>
    </div>

    <div class="ccc-form-section">
        <h2 class="ccc-form-section-title">Dates &amp; remarks</h2>
        <p class="ccc-form-section-text">The record date is used for the waste chart on the dashboard.</p>

        <div class="ccc-form-grid">
            <div class="ccc-field">
                <label for="expiry_date" class="ccc-label">Expiry date <span class="ccc-optional">(optional)</span></label>
                <input type="date" id="expiry_date" name="expiry_date"
                       value="{{ old('expiry_date', $wasteExpiryRecord->expiry_date?->format('Y-m-d')) }}"
                       class="ccc-input @error('expiry_date') is-invalid @enderror">
                <p class="ccc-help">Leave empty if the item has no expiry date, e.g. damaged packaging.</p>
                <x-field-error name="expiry_date" />
            </div>

            <div class="ccc-field">
                <label for="record_date" class="ccc-label">Record date <span class="ccc-required">*</span></label>
                <input type="date" id="record_date" name="record_date" required
                       max="{{ now()->toDateString() }}"
                       value="{{ old('record_date', $wasteExpiryRecord->record_date?->format('Y-m-d') ?? now()->toDateString()) }}"
                       class="ccc-input @error('record_date') is-invalid @enderror">
                <p class="ccc-help">Today is filled in for you. It cannot be a future date.</p>
                <x-field-error name="record_date" />
            </div>

            <div class="ccc-field is-full">
                <label for="description" class="ccc-label">Description / remarks</label>
                <textarea id="description" name="description" rows="4" maxlength="2000"
                          placeholder="Enter additional details..."
                          class="ccc-input @error('description') is-invalid @enderror">{{ old('description', $wasteExpiryRecord->description) }}</textarea>
                <x-field-error name="description" />
            </div>
        </div>
    </div>

    <div class="ccc-form-actions">
        <button type="submit" class="ccc-btn ccc-btn-primary">
            <x-icon name="check" /> {{ $submitLabel }}
        </button>
        <a href="{{ route('waste-expiry.index') }}" class="ccc-btn ccc-btn-secondary">Cancel</a>
    </div>
</form>

@push('scripts')
    <script src="{{ asset('js/waste-form.js') }}?v={{ filemtime(public_path('js/waste-form.js')) }}" defer></script>
@endpush
