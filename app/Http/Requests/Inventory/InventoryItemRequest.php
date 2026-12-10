<?php

namespace App\Http\Requests\Inventory;

use App\Models\InventoryItem;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

// Module 1: validation for adding and editing an inventory item (the same
// field rules for both). The edit form also sends the values it was opened
// with, so a save can tell what was changed on the form from what someone
// else changed in the meantime (see InventoryItemController::update).
class InventoryItemRequest extends FormRequest
{
    // The fields of the add and edit forms
    public const FIELDS = ['item_name', 'category', 'unit', 'quantity', 'minimum_stock', 'unit_price'];

    public const RELOAD = 'The form has been reloaded with the current values: please check them and make your changes again.';

    public const OUTDATED_FORM = 'Your changes were not saved because this edit form was out of date or incomplete. ' . self::RELOAD;

    // Access is checked by the routes' "role:admin,staff" middleware
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [];

        // The values the edit form was opened with (one hidden field each)
        if ($this->isEditing()) {
            $rules = [
                'original' => ['required', 'array'],
                'original.item_name' => ['present', 'nullable', 'string'],
                'original.category' => ['present', 'nullable', 'string'],
                'original.unit' => ['present', 'nullable', 'string'],
                'original.quantity' => ['required', 'numeric'],
                'original.minimum_stock' => ['required', 'numeric'],
                'original.unit_price' => ['required', 'numeric'],
            ];
        }

        return $rules + [
            'item_name' => ['required', 'string', 'max:255'],
            'category' => ['required', 'in:' . implode(',', InventoryItem::CATEGORIES)],
            'unit' => ['required', 'in:' . implode(',', InventoryItem::UNITS)],
            'quantity' => ['required', 'numeric', 'min:0'],
            'minimum_stock' => ['required', 'numeric', 'min:0'],
            'unit_price' => ['required', 'numeric', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'original.required' => self::OUTDATED_FORM,
            'original.array' => self::OUTDATED_FORM,
            'original.*.present' => self::OUTDATED_FORM,
            'original.*.required' => self::OUTDATED_FORM,
            'original.*.string' => self::OUTDATED_FORM,
            'original.*.numeric' => self::OUTDATED_FORM,
        ];
    }

    // Without the values it was opened with, an edit cannot be checked
    // against changes made in the meantime, so nothing is saved. The edit
    // form is shown again with the item's current values (not with the
    // submitted ones, which may be out of date).
    protected function failedValidation(Validator $validator)
    {
        $outdated = collect($validator->errors()->keys())
            ->contains(fn (string $key) => $key === 'original' || str_starts_with($key, 'original.'));

        if ($outdated && ! $this->expectsJson()) {
            throw new HttpResponseException(
                redirect()->route('inventory.edit', $this->route('id'))->with('error', self::OUTDATED_FORM)
            );
        }

        parent::failedValidation($validator);
    }

    // Editing an existing item (the route has bound it), not adding one
    private function isEditing(): bool
    {
        return $this->route('id') !== null;
    }
}
