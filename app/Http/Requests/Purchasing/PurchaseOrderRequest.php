<?php

namespace App\Http\Requests\Purchasing;

use App\Models\Purchase;
use App\Models\User;
use App\Services\Purchasing\PurchaseOrderLines;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

/**
 * The field rules of the purchase order form (create and edit): the
 * supplier, the notes and the item rows.
 *
 * Only once these pass are the rows checked against the inventory (chosen
 * item, duplicates, supported unit, saved price, whole pieces), priced on
 * the server and the order total checked: see PurchaseOrderLines, called
 * by PurchaseController.
 *
 * An edit also sends the version of the order its form was opened on
 * (C5). An edit with no valid version, or from a form opened before
 * someone else changed the order, is refused as a whole: the edit form is
 * shown again with the order as it is now. PurchaseController checks the
 * version once more on the locked order.
 */
class PurchaseOrderRequest extends FormRequest
{
    // Most items one purchase order can hold
    public const MAX_ITEMS = 50;

    public const RELOAD = 'The form has been reloaded with the order as it is now: please check it and make your changes again.';

    public const OUTDATED_FORM = 'Your changes were not saved because this edit form was out of date or incomplete. ' . self::RELOAD;

    // Access is decided by the routes' role:admin,staff middleware
    public function authorize(): bool
    {
        return true;
    }

    // The order being edited, with its items (null for a new order). It is
    // the order bound by the route, so a missing order is a 404 before
    // anything here runs.
    public function purchase(): ?Purchase
    {
        return $this->route('purchase')?->loadMissing('items');
    }

    // Once stock has been added, or the supplier has approved the order,
    // its items stay exactly as they are
    public function itemsLocked(): bool
    {
        $purchase = $this->purchase();

        return $purchase !== null && ($purchase->hasAddedStock() || $purchase->isApproved());
    }

    // An approved order always stays with its supplier, whatever is sent
    protected function prepareForValidation(): void
    {
        $purchase = $this->purchase();

        if ($purchase?->isApproved()) {
            $supplier = ['supplier_id' => $purchase->supplier_id];

            $this->merge($supplier);

            // Also on the application's request: that is the input sent back
            // to the form when validation fails
            $this->container->make('request')->merge($supplier);
        }
    }

    public function rules(): array
    {
        $purchase = $this->purchase();
        $existing = $purchase ? $purchase->items->keyBy('id') : collect();

        // A new order, or an order moved to another supplier, waits for that
        // supplier's approval, so the supplier needs an active portal account.
        // (Orders already with their supplier are not affected.)
        $assigningSupplier = ! $purchase
            || (string) $this->input('supplier_id') !== (string) $purchase->supplier_id;

        // An edit says which version of the order its form was opened on
        $rules = $purchase ? ['version' => ['required', 'string', 'regex:' . PurchaseOrderLines::VERSION_PATTERN]] : [];

        $rules += [
            'supplier_id' => array_values(array_filter([
                'bail',
                'required',
                Rule::exists('suppliers', 'id'),
                $assigningSupplier ? $this->supplierCanApprove(...) : null,
            ])),
            'notes' => ['nullable', 'string', 'max:2000'],
        ];

        if (! $this->itemsLocked()) {
            $rules += [
                'items' => ['required', 'array', 'min:1', 'max:' . self::MAX_ITEMS],
                'items.*' => ['array'],
                'items.*.id' => ['nullable', 'integer', Rule::in($existing->keys()->all())],
                'items.*.inventory_item_id' => ['nullable', 'integer', Rule::exists('inventory_items', 'id')],
                // At most two decimal places, so a quantity is never silently
                // rounded (e.g. 2.345 kg) or rounded down to zero (0.004 kg).
                // Pieces must also be whole numbers (checked per item in
                // PurchaseOrderLines).
                'items.*.quantity' => ['bail', 'required', 'numeric', 'decimal:0,2', 'gt:0', 'max:1000000'],
            ];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'version.required' => self::OUTDATED_FORM,
            'version.string' => self::OUTDATED_FORM,
            'version.regex' => self::OUTDATED_FORM,
            'supplier_id.required' => 'Please select a supplier.',
            'supplier_id.exists' => 'The selected supplier no longer exists.',
            'items.required' => 'Add at least one item to the order.',
            'items.min' => 'Add at least one item to the order.',
            'items.max' => 'A purchase order can have at most ' . self::MAX_ITEMS . ' items.',
            'items.*.id.in' => 'Item :position does not belong to this order.',
            'items.*.inventory_item_id.exists' => 'Item :position: the selected inventory item no longer exists.',
            'items.*.quantity.required' => 'Item :position: enter a quantity.',
            'items.*.quantity.numeric' => 'Item :position: the quantity must be a number.',
            'items.*.quantity.decimal' => 'Item :position: the quantity can have at most 2 decimal places (for example 2.35).',
            'items.*.quantity.gt' => 'Item :position: the quantity must be greater than zero.',
            'items.*.quantity.max' => 'Item :position: the quantity is too large.',
        ];
    }

    // An edit from a form opened before someone else changed the order. Also
    // checked when other fields failed, so the person is told why rather
    // than shown errors about rows that are no longer on the order.
    public function after(PurchaseOrderLines $lines): array
    {
        return [
            function (Validator $validator) use ($lines) {
                $purchase = $this->purchase();

                if ($purchase !== null
                    && ! $validator->errors()->has('version')
                    && ! hash_equals($lines->version($purchase), (string) $this->input('version'))) {
                    $validator->errors()->add('version', $this->changedByOthersMessage());
                }
            },
        ];
    }

    public function changedByOthersMessage(): string
    {
        return "Purchase order {$this->purchase()?->po_number} was changed by someone else while you were editing it, so your changes were not saved. "
            . self::RELOAD;
    }

    // An edit without the current version is never saved: show the edit form
    // again with the order as it is now (and so its current version), not
    // with the refused input
    protected function failedValidation(Validator $validator)
    {
        $purchase = $this->purchase();

        if ($purchase !== null && $validator->errors()->has('version') && ! $this->expectsJson()) {
            throw new HttpResponseException(
                redirect()->route('purchases.edit', $purchase)->with('error', $validator->errors()->first('version'))
            );
        }

        parent::failedValidation($validator);
    }

    // Validation rule: the supplier has an active portal account to approve with
    private function supplierCanApprove(string $attribute, mixed $value, \Closure $fail): void
    {
        $hasActiveAccount = User::where('role', 'supplier')
            ->where('supplier_id', $value)
            ->where('is_active', true)
            ->exists();

        if (! $hasActiveAccount) {
            $fail('The selected supplier has no active supplier portal account, so they cannot approve this order. Ask an administrator to create or enable their account first.');
        }
    }
}
