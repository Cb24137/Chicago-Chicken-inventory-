<?php

namespace Tests\Concerns;

use App\Models\InventoryItem;
use App\Models\StorageAssignment;
use App\Models\StorageLocation;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

// Module 3 test helpers shared by the storage reliability tests. The class
// using it provides $this->staff (a signed-in staff user).
trait WorksWithStorage
{
    protected function item(array $attributes = []): InventoryItem
    {
        return InventoryItem::create($attributes + [
            'item_name' => 'Frozen Chicken', 'category' => 'Food', 'unit' => 'kg',
            'quantity' => 30, 'minimum_stock' => 5, 'unit_price' => 12,
        ]);
    }

    protected function location(string $name, array $attributes = []): StorageLocation
    {
        return StorageLocation::create($attributes + ['name' => $name, 'type' => 'Freezer', 'is_active' => true]);
    }

    protected function assign(InventoryItem $item, StorageLocation $location, mixed $quantity, array $extra = []): TestResponse
    {
        return $this->actingAs($this->staff)->post(route('storage.assignments.store'), $extra + [
            'inventory_item_id' => $item->id,
            'storage_location_id' => $location->id,
            'quantity' => $quantity,
            'request_token' => (string) Str::uuid(),
        ]);
    }

    protected function transfer(InventoryItem $item, StorageLocation $from, StorageLocation $to, mixed $quantity, array $extra = []): TestResponse
    {
        return $this->actingAs($this->staff)->post(route('storage.transfers.store'), $extra + [
            'inventory_item_id' => $item->id,
            'from_location_id' => $from->id,
            'to_location_id' => $to->id,
            'quantity' => $quantity,
            'request_token' => (string) Str::uuid(),
        ]);
    }

    protected function correct(StorageAssignment $assignment, mixed $quantity, array $extra = []): TestResponse
    {
        return $this->actingAs($this->staff)->put(route('storage.assignments.update', $assignment), $extra + [
            'quantity' => $quantity,
            'reason' => 'Physical count',
            'request_token' => (string) Str::uuid(),
        ]);
    }

    // Quantity stored for an item in a location, e.g. "20.00" (null when none)
    protected function stored(InventoryItem $item, StorageLocation $location): ?string
    {
        return StorageAssignment::where('inventory_item_id', $item->id)
            ->where('storage_location_id', $location->id)
            ->value('quantity');
    }

    // Every row of the storage tables, the inventory stock and the activity
    // log: two equal snapshots mean nothing at all was changed
    protected function storageSnapshot(): array
    {
        return collect(['storage_locations', 'storage_assignments', 'storage_movements', 'storage_temperature_readings', 'activity_logs', 'notifications'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
            ->put('inventory_items', DB::table('inventory_items')->orderBy('id')->get(['id', 'quantity', 'unit'])->map(fn ($row) => (array) $row)->all())
            ->all();
    }

    // Open the location edit page as the signed-in user and read the form
    // as the browser would send it (every named input and selected option,
    // including the hidden version)
    protected function openLocationEditForm(StorageLocation $location): array
    {
        $html = $this->get(route('storage-locations.edit', $location))->assertOk()->getContent();

        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();

        $xpath = new DOMXPath($document);
        $forms = $xpath->query('//form[@action="' . route('storage-locations.update', $location) . '"]');
        $this->assertSame(1, $forms->length, 'The edit page should have one location update form.');

        $form = [];

        foreach ($xpath->query('.//input[@name] | .//select[@name] | .//textarea[@name]', $forms->item(0)) as $field) {
            /** @var DOMElement $field */
            $name = $field->getAttribute('name');

            if (in_array($name, ['_token', '_method'], true)) {
                continue;
            }

            $form[$name] = match ($field->tagName) {
                'select' => ($selected = $xpath->query('.//option[@selected]', $field))->length ? $selected->item(0)->getAttribute('value') : '',
                'textarea' => $field->textContent,
                default => $field->getAttribute('value'),
            };
        }

        return $form;
    }

    protected function assertErrorContains(TestResponse $response, string $field, string $text): void
    {
        $response->assertSessionHasErrors($field);
        $this->assertStringContainsString($text, session('errors')->first($field));
    }
}
