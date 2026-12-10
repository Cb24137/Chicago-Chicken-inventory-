<?php

namespace App\Http\Requests\Purchasing;

use Illuminate\Foundation\Http\FormRequest;

// Module 2: supplier details, when adding or editing a supplier
class SupplierRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Access is checked by the route's role:admin,staff middleware
        return true;
    }

    // Supplier details only. Quantities and costs are recorded
    // on purchase orders (PurchaseController), not on suppliers.
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string',
            'products_supplied' => 'nullable|string|max:255',
        ];
    }
}
