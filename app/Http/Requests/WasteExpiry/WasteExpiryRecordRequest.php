<?php

namespace App\Http\Requests\WasteExpiry;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Module 4: validation shared by creating and updating a waste record
class WasteExpiryRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Access is checked by the route's role:admin,staff middleware
        return true;
    }

    public function rules(): array
    {
        return [
            'item_name' => ['required', 'string', 'max:255'],
            'quantity' => ['required', 'numeric', 'gt:0'],
            // Free text, as before: the form offers a list of units, but any
            // text of up to 30 characters is accepted (a separate decision)
            'unit' => ['required', 'string', 'max:30'],
            'reason' => [
                'required',
                Rule::in(['expired', 'spoiled', 'damaged', 'other']),
            ],
            'expiry_date' => ['nullable', 'date'],
            'record_date' => ['required', 'date'],
            'description' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
