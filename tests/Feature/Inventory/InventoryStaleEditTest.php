<?php

namespace Tests\Feature\Inventory;

use App\Models\ActivityLog;
use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\StorageAssignment;
use App\Models\StorageLocation;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesPurchaseOrders;
use Tests\Concerns\EditsInventoryItems;
use Tests\TestCase;

/**
 * C8: an inventory edit form that was opened before the item changed.
 *
 * The edit form sends the values it was opened with. On saving, a field the
 * user did not change keeps the item's current value (so stock received in
 * the meantime is never overwritten), a field the user changed is saved if
 * nobody else changed it, and the whole save is refused if someone else
 * changed the same field. A form without those values is refused.
 *
 * Each test opens the real edit page and submits what the browser would.
 * The tests that run two requests at the same time are in
 * InventoryConcurrencyTest.
 */
class InventoryStaleEditTest extends TestCase
{
    use CreatesPurchaseOrders;
    use EditsInventoryItems;
    use RefreshDatabase;

    private const RELOAD = 'The form has been reloaded with the current values: please check them and make your changes again.';

    private User $staff;
    private User $otherStaff;
    private InventoryItem $chicken;
    private Purchase $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => 'staff', 'name' => 'Staff Sam']);
        $this->otherStaff = User::factory()->create(['role' => 'staff', 'name' => 'Staff Tina']);
        $this->chicken = InventoryItem::create([
            'item_name' => 'Chicken breast', 'category' => 'Food', 'unit' => 'kg',
            'quantity' => 5, 'minimum_stock' => 1, 'unit_price' => 8.50,
        ]);

        // 20 kg of chicken, approved by the supplier and ordered
        $this->order = $this->orderWithItem([
            'supplier_id' => Supplier::create(['name' => 'Fresh Farm', 'email' => 'orders@freshfarm.test'])->id,
            'inventory_item_id' => $this->chicken->id,
            'item_name' => 'Chicken breast',
            'quantity' => 20,
            'unit' => 'kg',
            'unit_price' => 8.50,
            'total_cost' => 170,
            'status' => 'ordered',
            'approval_status' => 'approved',
        ]);
    }

    public function test_the_edit_form_sends_the_values_it_was_opened_with(): void
    {
        $form = $this->actingAs($this->staff)->openInventoryEditForm($this->chicken);

        $this->assertSame([
            'item_name' => 'Chicken breast', 'category' => 'Food', 'unit' => 'kg',
            'quantity' => '5.00', 'minimum_stock' => '1.00', 'unit_price' => '8.50',
        ], $form['original'] ?? null);

        // The add form has nothing to compare with
        $this->get(route('inventory.create'))->assertOk()->assertDontSee('original[', false);
    }

    public function test_receiving_stock_while_an_old_edit_form_is_open_keeps_the_received_stock(): void
    {
        $form = $this->actingAs($this->staff)->openInventoryEditForm($this->chicken);

        $this->receiveTheOrder();
        $this->assertSame('25.00', $this->chicken->fresh()->quantity);

        // Only the price is changed on the form, which still shows 5 kg
        $this->actingAs($this->staff)
            ->put(route('inventory.update', $this->chicken->id), ['unit_price' => '9.00'] + $form)
            ->assertRedirect(route('inventory.index'))
            ->assertSessionHas('success', 'Inventory item updated successfully!');

        $chicken = $this->chicken->fresh();
        $this->assertSame('25.00', $chicken->quantity);
        $this->assertSame('9.00', $chicken->unit_price);
        $this->assertSame(['Updated inventory item “Chicken breast”: unit price'], $this->inventoryUpdates());
    }

    public function test_a_quantity_changed_on_an_old_form_after_stock_was_received_is_refused(): void
    {
        $form = $this->actingAs($this->staff)->openInventoryEditForm($this->chicken);

        $this->receiveTheOrder();

        $this->actingAs($this->staff)
            ->put(route('inventory.update', $this->chicken->id), ['quantity' => '7', 'unit_price' => '9.00'] + $form)
            ->assertRedirect(route('inventory.edit', $this->chicken->id))
            ->assertSessionHas('error', '“Chicken breast” was changed by someone else while you were editing it, so your changes were not saved. '
                . 'The stock quantity is now 25 kg (it was 5 kg when you opened the form). ' . self::RELOAD)
            ->assertSessionDoesntHaveErrors();

        // Nothing was saved
        $chicken = $this->chicken->fresh();
        $this->assertSame('25.00', $chicken->quantity);
        $this->assertSame('8.50', $chicken->unit_price);
        $this->assertSame([], $this->inventoryUpdates());

        // The reloaded form shows the current values, not the refused ones,
        // and saving it works
        $reloaded = $this->openInventoryEditForm($this->chicken);
        $this->assertSame(['25.00', '25.00', '8.50'], [$reloaded['quantity'], $reloaded['original']['quantity'] ?? null, $reloaded['unit_price']]);

        $this->put(route('inventory.update', $this->chicken->id), ['quantity' => '7'] + $reloaded)
            ->assertRedirect(route('inventory.index'));
        $this->assertSame('7.00', $this->chicken->fresh()->quantity);
    }

    public function test_two_staff_editing_different_fields_of_the_same_item_keep_both_changes(): void
    {
        $samsForm = $this->actingAs($this->staff)->openInventoryEditForm($this->chicken);
        $tinasForm = $this->actingAs($this->otherStaff)->openInventoryEditForm($this->chicken);

        $this->put(route('inventory.update', $this->chicken->id), ['unit_price' => '9.00'] + $tinasForm)
            ->assertRedirect(route('inventory.index'));

        $this->actingAs($this->staff)
            ->put(route('inventory.update', $this->chicken->id), ['minimum_stock' => '3'] + $samsForm)
            ->assertRedirect(route('inventory.index'));

        $chicken = $this->chicken->fresh();
        $this->assertSame(['9.00', '3.00', '5.00'], [$chicken->unit_price, $chicken->minimum_stock, $chicken->quantity]);
    }

    public function test_when_two_staff_change_the_same_field_the_later_save_is_refused(): void
    {
        $samsForm = $this->actingAs($this->staff)->openInventoryEditForm($this->chicken);
        $tinasForm = $this->actingAs($this->otherStaff)->openInventoryEditForm($this->chicken);

        $this->put(route('inventory.update', $this->chicken->id), ['unit_price' => '9.00'] + $tinasForm)
            ->assertRedirect(route('inventory.index'));

        $this->actingAs($this->staff)
            ->put(route('inventory.update', $this->chicken->id), ['unit_price' => '10.00', 'minimum_stock' => '3'] + $samsForm)
            ->assertRedirect(route('inventory.edit', $this->chicken->id))
            ->assertSessionHas('error', '“Chicken breast” was changed by someone else while you were editing it, so your changes were not saved. '
                . 'The unit price is now RM 9.00 (it was RM 8.50 when you opened the form). ' . self::RELOAD);

        $chicken = $this->chicken->fresh();
        $this->assertSame(['9.00', '1.00'], [$chicken->unit_price, $chicken->minimum_stock]);

        // Changing the same field is refused even when both chose the same
        // value: the second person is told about the change either way
        $this->put(route('inventory.update', $this->chicken->id), ['unit_price' => '9.00'] + $samsForm)
            ->assertRedirect(route('inventory.edit', $this->chicken->id))
            ->assertSessionHas('error', fn (string $message) => str_contains($message, 'The unit price is now RM 9.00'));

        $this->assertCount(1, $this->inventoryUpdates());
    }

    public function test_a_save_without_the_values_the_form_was_opened_with_is_refused(): void
    {
        $form = $this->actingAs($this->staff)->openInventoryEditForm($this->chicken);
        $refused = 'Your changes were not saved because this edit form was out of date or incomplete. ' . self::RELOAD;

        foreach ([
            'no original values' => fn (array $form) => collect($form)->except('original')->all(),
            'one original value missing' => fn (array $form) => ['original' => collect($form['original'])->except('quantity')->all()] + $form,
            'original values that are not values' => fn (array $form) => ['original' => 'stale'] + $form,
            'an original quantity that is not a number' => fn (array $form) => ['original' => ['quantity' => 'abc'] + $form['original']] + $form,
            'missing values and an invalid field' => fn (array $form) => collect(['item_name' => ''] + $form)->except('original')->all(),
        ] as $case => $tamper) {
            $this->put(route('inventory.update', $this->chicken->id), $tamper(['quantity' => '7', 'unit_price' => '9.00'] + $form))
                ->assertRedirect(route('inventory.edit', $this->chicken->id))
                ->assertSessionHas('error', $refused)
                ->assertSessionDoesntHaveErrors();

            $chicken = $this->chicken->fresh();
            $this->assertSame(['5.00', '8.50'], [$chicken->quantity, $chicken->unit_price], $case);
        }

        // JSON requests get the same message as a validation error
        $this->putJson(route('inventory.update', $this->chicken->id), collect($form)->except('original')->all())
            ->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message) => str_starts_with($message, $refused));

        $this->assertSame([], $this->inventoryUpdates());
    }

    public function test_after_a_validation_error_the_form_keeps_the_values_it_was_first_opened_with(): void
    {
        $form = $this->actingAs($this->staff)->openInventoryEditForm($this->chicken);

        $this->put(route('inventory.update', $this->chicken->id), ['item_name' => '', 'unit_price' => '9.00'] + $form)
            ->assertRedirect(route('inventory.edit', $this->chicken->id))
            ->assertSessionHasErrors('item_name');

        // The form shown again with the error still compares with 5 kg
        $retry = $this->openInventoryEditForm($this->chicken);
        $this->assertSame(['', '9.00', '5.00'], [$retry['item_name'], $retry['unit_price'], $retry['original']['quantity'] ?? null]);

        $this->receiveTheOrder();

        $this->actingAs($this->staff)
            ->put(route('inventory.update', $this->chicken->id), ['item_name' => 'Chicken breast'] + $retry)
            ->assertRedirect(route('inventory.index'));

        $chicken = $this->chicken->fresh();
        $this->assertSame(['25.00', '9.00'], [$chicken->quantity, $chicken->unit_price]);
    }

    public function test_an_old_form_is_checked_against_storage_with_the_quantity_that_is_kept(): void
    {
        $form = $this->actingAs($this->staff)->openInventoryEditForm($this->chicken);

        // Meanwhile 20 kg is received and 22 kg is put in the freezer
        $this->receiveTheOrder();
        $freezer = StorageLocation::create(['name' => 'Freezer A', 'type' => 'Freezer', 'is_active' => true]);
        $this->actingAs($this->otherStaff)->post(route('storage.assignments.store'), [
            'inventory_item_id' => $this->chicken->id, 'storage_location_id' => $freezer->id,
            'quantity' => '22', 'request_token' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        // Saving a price change from the old form keeps the 25 kg, so it is
        // not refused as stock below the 22 kg in storage
        $this->actingAs($this->staff)
            ->put(route('inventory.update', $this->chicken->id), ['unit_price' => '9.00'] + $form)
            ->assertRedirect(route('inventory.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame(['25.00', '9.00'], [$this->chicken->fresh()->quantity, $this->chicken->fresh()->unit_price]);
        $this->assertSame('22.00', StorageAssignment::sole()->quantity);
    }

    // ----- Helpers -----

    private function receiveTheOrder(): void
    {
        $this->actingAs($this->otherStaff)
            ->patch(route('purchases.receive', $this->order))
            ->assertSessionHas('success', fn (string $message) => str_contains($message, 'Stock added: 20 kg Chicken breast.'));
    }

    // The activity log entries of inventory item edits
    private function inventoryUpdates(): array
    {
        return ActivityLog::where('module', 'inventory')->where('action', 'updated')->orderBy('id')->pluck('description')->all();
    }
}
