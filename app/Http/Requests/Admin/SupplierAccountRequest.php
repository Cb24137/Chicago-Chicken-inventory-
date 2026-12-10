<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

// Administration: a supplier portal account's details, when creating or
// editing it. Who may manage accounts is checked by the admin middleware.
class SupplierAccountRequest extends FormRequest
{
    // Only supplier accounts are edited here. The account is the one already
    // loaded by route-model binding, so this needs no extra query; any other
    // account is "not found", before the submitted data is validated.
    public function authorize(): bool
    {
        $account = $this->route('account');

        return $account === null || $account->isSupplier();
    }

    protected function failedAuthorization()
    {
        abort(404);
    }

    public function rules(): array
    {
        $account = $this->route('account');

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($account?->id)],
            // One account per supplier record
            'supplier_id' => [
                'required',
                Rule::exists('suppliers', 'id'),
                Rule::unique('users', 'supplier_id')->ignore($account?->id),
            ],
            'password' => [$account ? 'nullable' : 'required', 'confirmed', Password::min(8)],
        ];
    }

    public function messages(): array
    {
        return [
            'supplier_id.required' => 'Please choose the supplier this account belongs to.',
            'supplier_id.exists' => 'The selected supplier no longer exists.',
            'supplier_id.unique' => 'This supplier already has a portal account. Each supplier can have only one.',
        ];
    }

    public function attributes(): array
    {
        return ['supplier_id' => 'supplier'];
    }
}
