<?php

namespace App\Http\Requests\Storage;

use App\Models\InventoryItem;
use App\Models\StorageLocation;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

// Add and edit a storage location (shared by store and update)
class StorageLocationRequest extends FormRequest
{
    public const RELOAD = 'The form has been reloaded with the current values: please check them and make your changes again.';

    // The edit form did not send the version it was opened with
    public const OUTDATED_FORM = 'Your changes were not saved because this edit form was out of date or incomplete. ' . self::RELOAD;

    // Someone else saved the location after this form was opened
    public const CHANGED_MEANWHILE = 'Your changes were not saved because this storage location was changed by someone else after you opened the form. ' . self::RELOAD;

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

            // Edits only: the version of the location the form was opened with
            'version' => $location ? ['required', 'string', 'size:64'] : ['exclude'],
        ];
    }

    // An edit form without a valid version is out of date: open the current
    // values again instead of showing field errors next to old values
    protected function failedValidation(Validator $validator)
    {
        $location = $this->route('storageLocation');

        if ($location && $validator->errors()->has('version') && ! $this->expectsJson()) {
            throw new HttpResponseException(
                redirect()->route('storage-locations.edit', $location)->with('error', self::OUTDATED_FORM)
            );
        }

        parent::failedValidation($validator);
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
        $data = Arr::except($this->validated(), 'version');

        if (! in_array($data['type'], StorageLocation::temperatureTypes(), true)) {
            $data['min_temperature'] = null;
            $data['max_temperature'] = null;
        }

        return $data;
    }
}
