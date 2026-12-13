<?php

namespace App\Http\Requests\WasteExpiry;

use App\Enums\WasteReason;
use App\Models\WasteExpiryRecord;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

// Module 4: authorisation and validation shared by creating and updating
// a waste record (one set of rules, so the two can never drift apart).
class WasteExpiryRecordRequest extends FormRequest
{
    // S2: the policy decides, before any value is validated or saved
    public function authorize()
    {
        $record = $this->route('wasteExpiryRecord');

        return $record instanceof WasteExpiryRecord
            ? Gate::inspect('update', $record)
            : Gate::inspect('create', WasteExpiryRecord::class);
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('item_name'))) {
            $this->merge(['item_name' => trim($this->input('item_name'))]);
        }
    }

    // S3 "validate input": server-side allow-lists and sanity checks. The
    // browser's own checks are only a convenience and can be bypassed.
    public function rules(): array
    {
        return [
            'item_name' => ['required', 'string', 'max:255'],
            // More than 0, at most two decimals, within the configured limit
            'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:' . config('waste.max_quantity')],
            'unit' => ['required', 'string', 'max:30', Rule::in(config('waste.units'))],
            'reason' => ['required', Rule::enum(WasteReason::class)],
            'expiry_date' => ['nullable', 'date'],
            // Waste is recorded after it happens, never for a future day
            'record_date' => ['required', 'date', 'before_or_equal:today'],
            'description' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'unit.in' => 'Please choose a unit from the list.',
            'quantity.decimal' => 'The quantity can have at most 2 decimal places.',
            'record_date.before_or_equal' => 'The record date cannot be in the future.',
        ];
    }
}
