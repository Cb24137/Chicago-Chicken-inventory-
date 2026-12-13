{{-- Shared storage location form (create + edit) --}}
@php
    $selectedStatus = (string) \App\Support\OldInput::get('is_active', $storageLocation->exists ? (int) $storageLocation->is_active : 1);
    $temperatureTypes = \App\Models\StorageLocation::temperatureTypes();
    $range = config('storage.temperature_range');
    // "100.00" -> "100", "-18.0" -> "-18"
    $decimal = fn ($value) => $value === null ? null : (str_contains((string) $value, '.') ? rtrim(rtrim((string) $value, '0'), '.') : (string) $value);
@endphp

@include('storage._styles')

<form method="POST" action="{{ $action }}" class="ccc-card ccc-form-card" data-storage-location-form>
    @csrf
    @if ($method !== 'POST')
        @method($method)
    @endif
    @if ($storageLocation->exists)
        {{-- The location as this form was opened: a save is refused if someone changed it since --}}
        <input type="hidden" name="version" value="{{ \App\Support\OldInput::get('version', $storageLocation->version()) }}">
    @endif

    <div class="ccc-form-section">
        <h2 class="ccc-form-section-title">Location details</h2>
        <p class="ccc-form-section-text">Freezers, refrigerators and dry storage areas used to keep stock.</p>

        <div class="ccc-form-grid">
            <div class="ccc-field is-full">
                <label for="name" class="ccc-label">Storage location name <span class="ccc-required">*</span></label>
                <input type="text" id="name" name="name" maxlength="255" required
                       value="{{ \App\Support\OldInput::get('name', $storageLocation->name) }}"
                       placeholder="Example: Freezer A"
                       class="ccc-input @error('name') is-invalid @enderror">
                <x-field-error name="name" />
            </div>

            <div class="ccc-field">
                <label for="type" class="ccc-label">Storage type <span class="ccc-required">*</span></label>
                <select id="type" name="type" required
                        class="ccc-input @error('type') is-invalid @enderror">
                    <option value="">Select storage type</option>
                    @foreach (\App\Models\StorageLocation::types() as $type)
                        <option value="{{ $type }}"
                                data-temperature="{{ in_array($type, $temperatureTypes, true) ? '1' : '0' }}"
                                @selected(\App\Support\OldInput::get('type', $storageLocation->type) === $type)>{{ $type }}</option>
                    @endforeach
                </select>
                <x-field-error name="type" />
            </div>

            <div class="ccc-field">
                <label for="is_active" class="ccc-label">Status <span class="ccc-required">*</span></label>
                <select id="is_active" name="is_active" required
                        class="ccc-input @error('is_active') is-invalid @enderror">
                    <option value="1" @selected($selectedStatus === '1')>Active</option>
                    <option value="0" @selected($selectedStatus === '0')>Inactive</option>
                </select>
                <x-field-error name="is_active" />
                <p class="ccc-help">Inactive locations cannot receive new stock. Stock already there can still be transferred out.</p>
            </div>

            <div class="ccc-field is-full">
                <label for="description" class="ccc-label">Description</label>
                <textarea id="description" name="description" rows="3" maxlength="1000"
                          placeholder="Describe this storage location"
                          class="ccc-input @error('description') is-invalid @enderror">{{ \App\Support\OldInput::get('description', $storageLocation->description) }}</textarea>
                <x-field-error name="description" />
            </div>
        </div>
    </div>

    <div class="ccc-form-section">
        <h2 class="ccc-form-section-title">Capacity <span class="ccc-optional">(optional)</span></h2>
        <p class="ccc-form-section-text">
            How much this location can hold, in one unit. Usage is only shown when every item stored here uses the same unit;
            kg, litres and pieces are never added together.
        </p>

        <div class="ccc-form-grid">
            <div class="ccc-field">
                <label for="capacity" class="ccc-label">Capacity</label>
                <input type="number" id="capacity" name="capacity" min="0.01" max="1000000" step="0.01"
                       value="{{ \App\Support\OldInput::get('capacity', $decimal($storageLocation->capacity)) }}"
                       placeholder="e.g. 100"
                       class="ccc-input @error('capacity') is-invalid @enderror">
                <x-field-error name="capacity" />
            </div>

            <div class="ccc-field">
                <label for="capacity_unit" class="ccc-label">Capacity unit</label>
                <select id="capacity_unit" name="capacity_unit"
                        class="ccc-input @error('capacity_unit') is-invalid @enderror">
                    <option value="">No capacity</option>
                    @foreach (\App\Models\InventoryItem::UNITS as $unit)
                        <option value="{{ $unit }}" @selected(\App\Support\OldInput::get('capacity_unit', $storageLocation->capacity_unit) === $unit)>{{ $unit }}</option>
                    @endforeach
                </select>
                <x-field-error name="capacity_unit" />
                <p class="ccc-help">A warning is shown at {{ config('storage.capacity_warning_percent') }}% full.</p>
            </div>
        </div>
    </div>

    <fieldset class="ccc-form-section" data-temperature-section style="border: 0; margin: 0; min-width: 0;">
        <h2 class="ccc-form-section-title">Temperature limits <span class="ccc-optional">(optional)</span></h2>
        <p class="ccc-form-section-text">
            Safe range for {{ implode(' and ', $temperatureTypes) }} locations. Manually recorded readings outside it raise a warning.
            Food safety guidance is usually -18 °C or colder for freezers and 0 °C to 5 °C for refrigerators.
        </p>

        <div class="ccc-form-grid">
            <div class="ccc-field">
                <label for="min_temperature" class="ccc-label">Minimum (°C)</label>
                <div class="ccc-input-group is-suffix">
                    <input type="number" id="min_temperature" name="min_temperature" step="0.1" min="{{ $range['min'] }}" max="{{ $range['max'] }}"
                           value="{{ \App\Support\OldInput::get('min_temperature', $decimal($storageLocation->min_temperature)) }}"
                           placeholder="e.g. 0"
                           class="ccc-input @error('min_temperature') is-invalid @enderror">
                    <span class="ccc-input-addon">°C</span>
                </div>
                <x-field-error name="min_temperature" />
            </div>

            <div class="ccc-field">
                <label for="max_temperature" class="ccc-label">Maximum (°C)</label>
                <div class="ccc-input-group is-suffix">
                    <input type="number" id="max_temperature" name="max_temperature" step="0.1" min="{{ $range['min'] }}" max="{{ $range['max'] }}"
                           value="{{ \App\Support\OldInput::get('max_temperature', $decimal($storageLocation->max_temperature)) }}"
                           placeholder="e.g. 5"
                           class="ccc-input @error('max_temperature') is-invalid @enderror">
                    <span class="ccc-input-addon">°C</span>
                </div>
                <x-field-error name="max_temperature" />
            </div>
        </div>
    </fieldset>

    @if ($storageLocation->exists)
        <div class="ccc-form-section">
            <h2 class="ccc-form-section-title">Legacy item count <span class="ccc-optional">(kept for reference)</span></h2>
            <p class="ccc-form-section-text">
                A number entered before inventory assignments existed. It has no unit and does not change stock levels.
                Once this location's real items are assigned, you can clear it.
            </p>

            <div class="ccc-form-grid">
                <div class="ccc-field">
                    <label for="quantity" class="ccc-label">Quantity (items) <span class="ccc-optional">(optional)</span></label>
                    <input type="number" id="quantity" name="quantity" min="0" max="1000000" step="1"
                           value="{{ \App\Support\OldInput::get('quantity', $storageLocation->quantity) }}"
                           placeholder="e.g. 40"
                           class="ccc-input @error('quantity') is-invalid @enderror">
                    <x-field-error name="quantity" />
                </div>
            </div>
        </div>
    @endif

    <div class="ccc-form-actions">
        <button type="submit" class="ccc-btn ccc-btn-primary" data-submit-once>
            <x-icon name="check" /> {{ $submitLabel }}
        </button>
        <a href="{{ $storageLocation->exists ? route('storage-locations.show', $storageLocation) : route('storage-locations.index') }}" class="ccc-btn ccc-btn-secondary">Cancel</a>
    </div>
</form>

@push('scripts')
    <script src="{{ asset('js/storage-forms.js') }}?v={{ filemtime(public_path('js/storage-forms.js')) }}" defer></script>
@endpush
