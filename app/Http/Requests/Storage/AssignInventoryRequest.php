<?php

namespace App\Http\Requests\Storage;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Assign Module 1 inventory stock to a storage location. Stock limits are
// checked again by App\Services\Storage\StorageAllocation inside a transaction.
class AssignInventoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('manage-storage');
    }

    public function rules(): array
    {
        return [
            'inventory_item_id' => ['required', 'integer', Rule::exists('inventory_items', 'id')],
            'storage_location_id' => ['required', 'integer', Rule::exists('storage_locations', 'id')->where('is_active', true)],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,2'],
            'notes' => ['nullable', 'string', 'max:500'],
            'add_to_existing' => ['nullable', 'boolean'],
            'request_token' => ['required', 'uuid'],
        ];
    }

    public function messages(): array
    {
        return [
            'inventory_item_id.required' => 'Choose the inventory item to assign.',
            'inventory_item_id.exists' => 'Choose an item from the inventory list.',
            'storage_location_id.required' => 'Choose a storage location.',
            'storage_location_id.exists' => 'Choose an active storage location. Inactive locations cannot receive new stock.',
            'quantity.required' => 'Enter the quantity to assign.',
            'quantity.numeric' => 'The quantity must be a number.',
            'quantity.gt' => 'Enter a quantity greater than zero.',
            'quantity.decimal' => 'Enter the quantity with at most 2 decimal places.',
            'request_token.required' => 'This form has expired. Reload the page and try again.',
            'request_token.uuid' => 'This form has expired. Reload the page and try again.',
        ];
    }
}
