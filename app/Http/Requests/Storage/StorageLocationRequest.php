<?php

namespace App\Http\Requests\Storage;

use App\Models\InventoryItem;
use App\Models\StorageLocation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Add and edit a storage location (shared by store and update)
class StorageLocationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('manage-storage');
    }

    public function rules(): array
    {
        $location = $this->route('storageLocation');
        $range = config('storage.temperature_range');
        $temperature = ['nullable', 'numeric', 'decimal:0,1', "between:{$range['min']},{$range['max']}"];

        // Limits only apply to types with temperature monitoring
        $noLimitsForType = Rule::prohibitedIf(fn () => ! in_array($this->input('type'), StorageLocation::temperatureTypes(), true));

        return [
            'name' => ['required', 'string', 'max:255', 'not_regex:/\d/', Rule::unique('storage_locations', 'name')->ignore($location?->id)],
            'type' => ['required', Rule::in(StorageLocation::types())],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['required', 'boolean'],

            // Legacy item count (whole number, no unit, not linked to stock)
            'quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],

            'capacity' => ['nullable', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,2', 'required_with:capacity_unit'],
            'capacity_unit' => ['nullable', Rule::in(InventoryItem::UNITS), 'required_with:capacity'],

            'min_temperature' => [...$temperature, $noLimitsForType],
            'max_temperature' => [
                ...$temperature,
                $noLimitsForType,
                Rule::when(is_numeric($this->input('min_temperature')), ['gte:min_temperature']),
            ],
        ];
    }

    public function messages(): array
    {
        $types = implode(' and ', StorageLocation::temperatureTypes());

        return [
            'name.unique' => 'Another storage location already uses this name.',
            'name.not_regex' => 'Invalid input: the storage location name cannot contain numbers.',
            'type.in' => 'Choose one of the listed storage types.',
            'quantity.integer' => 'The legacy item count must be a whole number.',
            'capacity.gt' => 'Enter a capacity greater than zero, or leave it empty.',
            'capacity.required_with' => 'Enter the capacity amount for the selected unit.',
            'capacity_unit.required_with' => 'Choose the unit the capacity is measured in.',
            'capacity_unit.in' => 'Choose kg, litre or pcs.',
            'min_temperature.prohibited' => "Temperature limits are only used for {$types} locations. Clear them or choose one of those types.",
            'max_temperature.prohibited' => "Temperature limits are only used for {$types} locations. Clear them or choose one of those types.",
            'max_temperature.gte' => 'The maximum temperature must be the same as or higher than the minimum.',
            'min_temperature.between' => 'Enter a temperature between :min °C and :max °C.',
            'max_temperature.between' => 'Enter a temperature between :min °C and :max °C.',
        ];
    }

    public function attributes(): array
    {
        return [
            'is_active' => 'status',
            'quantity' => 'legacy item count',
            'capacity_unit' => 'capacity unit',
            'min_temperature' => 'minimum temperature',
            'max_temperature' => 'maximum temperature',
        ];
    }

    // Validated data, with temperature limits cleared for types that do not use them
    public function locationData(): array
    {
        $data = $this->validated();

        if (! in_array($data['type'], StorageLocation::temperatureTypes(), true)) {
            $data['min_temperature'] = null;
            $data['max_temperature'] = null;
        }

        return $data;
    }
}
