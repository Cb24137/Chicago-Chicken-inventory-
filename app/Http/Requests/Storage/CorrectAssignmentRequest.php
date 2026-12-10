<?php

namespace App\Http\Requests\Storage;

use Illuminate\Foundation\Http\FormRequest;

// Edit Assigned Quantity for one item in one location (e.g. after a
// physical count). 0 removes the item from the location.
class CorrectAssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('manage-storage');
    }

    public function rules(): array
    {
        return [
            'quantity' => ['required', 'numeric', 'min:0', 'max:1000000', 'decimal:0,2'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'request_token' => ['required', 'uuid'],
        ];
    }

    public function messages(): array
    {
        return [
            'quantity.required' => 'Enter the new quantity. Enter 0 to remove the item from this location.',
            'quantity.numeric' => 'The quantity must be a number.',
            'quantity.min' => 'The quantity cannot be negative. Enter 0 to remove the item from this location.',
            'quantity.decimal' => 'Enter the quantity with at most 2 decimal places.',
            'reason.required' => 'Explain why the quantity is being changed, for example "Physical count".',
            'reason.min' => 'Explain why the quantity is being changed, for example "Physical count".',
            'request_token.required' => 'This form has expired. Reload the page and try again.',
            'request_token.uuid' => 'This form has expired. Reload the page and try again.',
        ];
    }
}
