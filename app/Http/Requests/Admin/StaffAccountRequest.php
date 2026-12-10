<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

// Administration: a staff account's details, when creating or editing it.
// Who may manage staff is checked by the route's admin middleware.
class StaffAccountRequest extends FormRequest
{
    // Only staff accounts are edited here. The account is the one already
    // loaded by route-model binding, so this needs no extra query; any other
    // account is "not found", before the submitted data is validated.
    public function authorize(): bool
    {
        $staff = $this->route('staff');

        return $staff === null || $staff->isStaff();
    }

    protected function failedAuthorization()
    {
        abort(404);
    }

    public function rules(): array
    {
        $staff = $this->route('staff');

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($staff?->id)],
            // At least 5 characters, as before (a separate decision). When
            // editing, a blank password keeps the current one.
            'password' => [$staff ? 'nullable' : 'required', 'confirmed', Password::min(5)],
        ];
    }
}
