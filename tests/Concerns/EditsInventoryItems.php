<?php

namespace Tests\Concerns;

use App\Models\InventoryItem;
use DOMDocument;
use DOMElement;
use DOMXPath;

// Submitting the inventory edit form in tests. The form sends the values it
// was opened with ("original[...]") as well as the fields typed in, so a
// save can tell what the user changed from what someone else changed in the
// meantime (C8, InventoryItemController::update).
trait EditsInventoryItems
{
    // The fields of the edit form, as the form sends them
    private array $inventoryFormFields = ['item_name', 'category', 'unit', 'quantity', 'minimum_stock', 'unit_price'];

    // What a freshly opened edit form sends: the item as it is now as the
    // original values, the item's current values, then the fields typed in
    protected function inventoryEditForm(InventoryItem $item, array $typed = []): array
    {
        $current = $item->fresh()->only($this->inventoryFormFields);

        return array_merge($current, $typed, ['original' => $current]);
    }

    // Open the edit page as the signed-in user and read the form exactly as
    // the browser would send it: every named input and selected option
    // (without the CSRF token and method fields)
    protected function openInventoryEditForm(InventoryItem $item): array
    {
        $html = $this->get(route('inventory.edit', $item->id))->assertOk()->getContent();

        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();

        $xpath = new DOMXPath($document);
        $forms = $xpath->query('//form[@action="' . route('inventory.update', $item->id) . '"]');
        $this->assertSame(1, $forms->length, 'The edit page should have one inventory update form.');

        $pairs = [];

        foreach ($xpath->query('.//input[@name] | .//select[@name]', $forms->item(0)) as $field) {
            /** @var DOMElement $field */
            $name = $field->getAttribute('name');

            if (in_array($name, ['_token', '_method'], true)) {
                continue;
            }

            if ($field->tagName === 'select') {
                $selected = $xpath->query('.//option[@selected]', $field);
                $value = $selected->length ? $selected->item(0)->getAttribute('value') : '';
            } else {
                $value = $field->getAttribute('value');
            }

            $pairs[] = rawurlencode($name) . '=' . rawurlencode($value);
        }

        parse_str(implode('&', $pairs), $form);

        return $form;
    }
}
