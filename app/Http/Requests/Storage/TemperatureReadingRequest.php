<?php

namespace App\Http\Requests\Storage;

use Illuminate\Foundation\Http\FormRequest;

// A temperature read from the unit's thermometer and entered by hand
class TemperatureReadingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('manage-storage');
    }

    public function rules(): array
    {
        $range = config('storage.temperature_range');

        return [
            'temperature' => ['required', 'numeric', 'decimal:0,1', "between:{$range['min']},{$range['max']}"],
            'recorded_at' => ['required', 'date_format:Y-m-d\TH:i', 'before_or_equal:now'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'temperature.required' => 'Enter the temperature shown on the thermometer.',
            'temperature.numeric' => 'The temperature must be a number, for example -18 or 3.5.',
            'temperature.decimal' => 'Enter the temperature with at most 1 decimal place.',
            'temperature.between' => 'Enter a temperature between :min °C and :max °C.',
            'recorded_at.required' => 'Enter the date and time of the reading.',
            'recorded_at.date_format' => 'Enter a valid date and time.',
            'recorded_at.before_or_equal' => 'The reading time cannot be in the future.',
        ];
    }

    public function attributes(): array
    {
        return ['recorded_at' => 'reading time'];
    }
}
