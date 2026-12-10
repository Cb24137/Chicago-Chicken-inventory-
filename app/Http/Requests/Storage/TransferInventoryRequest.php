<?php

namespace App\Http\Requests\Storage;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Move stock between two storage locations. Quantities are checked again by
// App\Services\Storage\StorageAllocation inside a transaction.
class TransferInventoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('manage-storage');
    }

    public function rules(): array
    {
        return [
            'inventory_item_id' => ['required', 'integer', Rule::exists('inventory_items', 'id')],
            'from_location_id' => ['required', 'integer', Rule::exists('storage_locations', 'id')],
            'to_location_id' => [
                'required',
                'integer',
                'different:from_location_id',
                Rule::exists('storage_locations', 'id')->where('is_active', true),
            ],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,2'],
            'reason' => ['nullable', 'string', 'max:500'],
            'request_token' => ['required', 'uuid'],
        ];
    }

    public function messages(): array
    {
        return [
            'inventory_item_id.required' => 'Choose the inventory item to transfer.',
            'inventory_item_id.exists' => 'Choose an item from the inventory list.',
            'from_location_id.required' => 'Choose the location the stock is moving from.',
            'from_location_id.exists' => 'Choose a location from the list.',
            'to_location_id.required' => 'Choose the destination location.',
            'to_location_id.different' => 'Choose a different destination. Stock cannot be transferred to the location it is already in.',
            'to_location_id.exists' => 'Choose an active destination. Stock cannot be transferred to an inactive location.',
            'quantity.required' => 'Enter the quantity to transfer.',
            'quantity.numeric' => 'The quantity must be a number.',
            'quantity.gt' => 'Enter a quantity greater than zero.',
            'quantity.decimal' => 'Enter the quantity with at most 2 decimal places.',
            'request_token.required' => 'This form has expired. Reload the page and try again.',
            'request_token.uuid' => 'This form has expired. Reload the page and try again.',
        ];
    }
}
