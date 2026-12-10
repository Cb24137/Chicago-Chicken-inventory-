<?php

namespace Tests\Feature\Inventory;

use App\Models\InventoryItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EditsInventoryItems;
use Tests\TestCase;

// Module 1: validation and missing-record handling for inventory items,
// recorded before the MVC reorganisation moves this validation into a
// Form Request. Behaviour must stay exactly the same.
class InventoryValidationTest extends TestCase
{
    use EditsInventoryItems;
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => 'staff']);
    }

    private function validItem(array $overrides = []): array
    {
        return array_merge([
            'item_name' => 'Chicken',
            'category' => 'Food',
            'unit' => 'kg',
            'quantity' => '10',
            'minimum_stock' => '2',
            'unit_price' => '13.00',
        ], $overrides);
    }

    private function savedItem(): InventoryItem
    {
        return InventoryItem::create($this->validItem());
    }

    private function unchanged(InventoryItem $item): void
    {
        $fresh = $item->fresh();

        $this->assertSame(
            ['Chicken', 'Food', 'kg', '10.00', '2.00', '13.00'],
            [$fresh->item_name, $fresh->category, $fresh->unit, $fresh->quantity, $fresh->minimum_stock, $fresh->unit_price],
        );
    }

    public function test_every_field_is_required(): void
    {
        $this->actingAs($this->staff)->post(route('inventory.store'), [])
            ->assertSessionHasErrors(['item_name', 'category', 'unit', 'quantity', 'minimum_stock', 'unit_price']);

        $this->assertSame(0, InventoryItem::count());
    }

    public function test_invalid_values_are_rejected_when_creating(): void
    {
        $invalid = [
            'item_name' => [str_repeat('x', 256)],
            'category' => ['Meat', ''],
            'unit' => ['g', 'litres', 'box'],
            'quantity' => ['-1', 'lots'],
            'minimum_stock' => ['-0.5', 'abc'],
            'unit_price' => ['-1', 'free'],
        ];

        foreach ($invalid as $field => $values) {
            foreach ($values as $value) {
                $this->actingAs($this->staff)
                    ->post(route('inventory.store'), $this->validItem([$field => $value]))
                    ->assertSessionHasErrors($field);
            }
        }

        $this->assertSame(0, InventoryItem::count());
    }

    public function test_every_category_and_unit_and_zero_amounts_are_accepted(): void
    {
        foreach (InventoryItem::CATEGORIES as $category) {
            foreach (InventoryItem::UNITS as $unit) {
                $this->actingAs($this->staff)
                    ->post(route('inventory.store'), $this->validItem([
                        'item_name' => "{$category} {$unit}", 'category' => $category, 'unit' => $unit,
                        'quantity' => '0', 'minimum_stock' => '0', 'unit_price' => '0',
                    ]))
                    ->assertSessionHasNoErrors()
                    ->assertRedirect(route('inventory.index'));
            }
        }

        $this->assertSame(count(InventoryItem::CATEGORIES) * count(InventoryItem::UNITS), InventoryItem::count());
        $this->assertSame(['0.00'], InventoryItem::pluck('unit_price')->unique()->values()->all());
    }

    public function test_invalid_updates_are_rejected_and_change_nothing(): void
    {
        $item = $this->savedItem();

        foreach ([
            ['item_name' => ''],
            ['category' => 'Meat'],
            ['unit' => 'g'],
            ['quantity' => '-1'],
            ['minimum_stock' => 'abc'],
            ['unit_price' => '-0.01'],
        ] as $change) {
            $this->actingAs($this->staff)
                ->put(route('inventory.update', $item->id), $this->inventoryEditForm($item, $this->validItem(array_merge(['item_name' => 'Renamed'], $change))))
                ->assertSessionHasErrors(array_key_first($change));

            $this->unchanged($item);
        }
    }

    public function test_missing_items_give_not_found_and_change_nothing(): void
    {
        $item = $this->savedItem();
        $missing = $item->id + 100;

        $this->actingAs($this->staff);
        $this->get(route('inventory.show', $missing))->assertNotFound();
        $this->get(route('inventory.edit', $missing))->assertNotFound();
        $this->put(route('inventory.update', $missing), $this->validItem())->assertNotFound();
        $this->delete(route('inventory.destroy', $missing))->assertNotFound();

        // A missing item is "not found" even when the submitted data is also
        // invalid: the item is looked up before the data is validated
        $this->put(route('inventory.update', $missing), ['item_name' => '', 'quantity' => '-1'])
            ->assertNotFound()
            ->assertSessionDoesntHaveErrors();
        $this->put(route('inventory.update', $missing), [])->assertNotFound();

        // Non-numeric ids. Characterization of current routing: the details
        // route only accepts numbers, but PUT/DELETE /inventory/{id} do not,
        // so GET /inventory/abc answers 405 (method not allowed), not 404.
        // Nothing is shown or changed either way.
        $this->get('/inventory/abc')->assertStatus(405);
        $this->get('/inventory/abc/edit')->assertNotFound();

        $this->assertSame(1, InventoryItem::count());
        $this->unchanged($item);
    }

    public function test_extra_fields_sent_by_the_browser_are_ignored(): void
    {
        $this->actingAs($this->staff)
            ->post(route('inventory.store'), $this->validItem(['id' => 999, 'created_at' => '2000-01-01 00:00:00']))
            ->assertSessionHasNoErrors();

        $item = InventoryItem::sole();
        $this->assertNotSame(999, $item->id);
        $this->assertNotSame('2000-01-01', $item->created_at->toDateString());
    }
}
