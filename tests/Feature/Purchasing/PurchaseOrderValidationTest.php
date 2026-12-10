<?php

namespace Tests\Feature\Purchasing;

use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPurchaseOrders;
use Tests\Concerns\ReadsOrderVersions;
use Tests\TestCase;

// Pins the purchase order validation exactly as users meet it: the error keys
// and messages, which checks run first, where a failed form goes back to, the
// input kept for the form, and the 404/403 responses that come before any
// validation. Written before the rules moved into a Form Request.
class PurchaseOrderValidationTest extends TestCase
{
    use CreatesPurchaseOrders;
    use ReadsOrderVersions;
    use RefreshDatabase;

    private User $staff;
    private Supplier $supplier;
    private Supplier $otherSupplier;
    private InventoryItem $chicken;
    private InventoryItem $buns;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => 'staff']);
        $this->supplier = Supplier::create(['name' => 'Example Food Supplier']);
        $this->otherSupplier = Supplier::create(['name' => 'Other Food Supplier']);
        $this->supplierPortalAccount($this->supplier);
        $this->supplierPortalAccount($this->otherSupplier);
        $this->chicken = $this->inventoryItem('Chicken', 'kg', 13.00);
        $this->buns = $this->inventoryItem('Burger Buns', 'pcs', 0.55);
    }

    private function inventoryItem(string $name, string $unit, ?float $price): InventoryItem
    {
        return InventoryItem::create([
            'item_name' => $name,
            'category' => 'Food',
            'unit' => $unit,
            'quantity' => 5,
            'minimum_stock' => 1,
            'unit_price' => $price,
        ]);
    }

    private function form(array $overrides = []): array
    {
        return array_merge([
            'supplier_id' => $this->supplier->id,
            'notes' => 'Deliver before 9am',
            'items' => [['inventory_item_id' => $this->chicken->id, 'quantity' => '2']],
        ], $overrides);
    }

    // Every error in the session, by key, in the order they were added
    private function errors(): array
    {
        return session('errors')?->getBag('default')->toArray() ?? [];
    }

    private function placeOrder(): Purchase
    {
        $this->actingAs($this->staff)->post(route('purchases.store'), $this->form())->assertSessionHasNoErrors();

        return Purchase::with('items')->latest('id')->firstOrFail();
    }

    private function assertStoreErrors(array $form, array $expected): void
    {
        $this->actingAs($this->staff)
            ->from(route('purchases.create'))
            ->post(route('purchases.store'), $form)
            ->assertRedirect(route('purchases.create'));

        $this->assertSame($expected, $this->errors(), json_encode($form));
    }

    // ---------- Supplier and notes ----------

    public function test_supplier_and_notes_rules_and_messages(): void
    {
        $cases = [
            [['supplier_id' => ''], ['supplier_id' => ['Please select a supplier.']]],
            [['supplier_id' => 99999], ['supplier_id' => ['The selected supplier no longer exists.']]],
            [['supplier_id' => 'abc'], ['supplier_id' => ['The selected supplier no longer exists.']]],
            [['notes' => str_repeat('n', 2001)], ['notes' => ['The notes field must not be greater than 2000 characters.']]],
            [['notes' => ['not', 'text']], ['notes' => ['The notes field must be a string.']]],
        ];

        foreach ($cases as [$overrides, $expected]) {
            $this->assertStoreErrors($this->form($overrides), $expected);
        }

        $this->assertSame(0, Purchase::count());

        // The typed values come back to the form
        $this->from(route('purchases.create'))->post(route('purchases.store'), $this->form(['supplier_id' => '', 'notes' => 'Keep me']))
            ->assertSessionHasInput('notes', 'Keep me')
            ->assertSessionHasInput('items', [['inventory_item_id' => $this->chicken->id, 'quantity' => '2']]);

        // Limits are inclusive, and empty notes are saved as nothing
        $this->post(route('purchases.store'), $this->form(['notes' => str_repeat('n', 2000)]))->assertSessionHasNoErrors();
        $this->post(route('purchases.store'), $this->form(['notes' => '']))->assertSessionHasNoErrors();
        $this->assertSame([2000, null], Purchase::orderBy('id')->pluck('notes')->map(fn ($n) => $n === null ? null : strlen($n))->all());
    }

    // ---------- Item rows (first stage: the field rules) ----------

    public function test_item_field_rules_and_messages(): void
    {
        $row = fn (array $overrides = []) => array_merge(['inventory_item_id' => $this->chicken->id, 'quantity' => '2'], $overrides);

        $cases = [
            [['items' => null], ['items' => ['Add at least one item to the order.']]],
            [['items' => []], ['items' => ['Add at least one item to the order.']]],
            [['items' => 'abc'], ['items' => ['The items field must be an array.']]],
            [['items' => array_fill(0, 51, $row())], ['items' => ['A purchase order can have at most 50 items.']]],
            [['items' => ['x']], [
                'items.0' => ['The items.0 field must be an array.'],
                'items.0.quantity' => ['Item 1: enter a quantity.'],
            ]],
            [['items' => [$row(['quantity' => ''])]], ['items.0.quantity' => ['Item 1: enter a quantity.']]],
            [['items' => [$row(['quantity' => '1000000.01'])]], ['items.0.quantity' => ['Item 1: the quantity is too large.']]],
            [['items' => [$row(['quantity' => '-1'])]], ['items.0.quantity' => ['Item 1: the quantity must be greater than zero.']]],
            [['items' => [$row(['quantity' => '1.234'])]], ['items.0.quantity' => ['Item 1: the quantity can have at most 2 decimal places (for example 2.35).']]],
            [['items' => [$row(['id' => 'abc'])]], ['items.0.id' => ['The items.0.id field must be an integer.', 'Item 1 does not belong to this order.']]],
            [['items' => [$row(['id' => 5])]], ['items.0.id' => ['Item 1 does not belong to this order.']]],
            // (Laravel skips the database lookup once the value is not an integer)
            [['items' => [$row(['inventory_item_id' => 'abc'])]], ['items.0.inventory_item_id' => ['The items.0.inventory_item_id field must be an integer.']]],
            [['items' => [$row(['inventory_item_id' => 99999])]], ['items.0.inventory_item_id' => ['Item 1: the selected inventory item no longer exists.']]],
        ];

        foreach ($cases as [$overrides, $expected]) {
            $this->assertStoreErrors($this->form($overrides), $expected);
        }

        $this->assertSame(0, Purchase::count());

        // The limits are inclusive: 50 items, and a quantity of 1,000,000
        $items = collect(range(1, 50))->map(fn ($n) => ['inventory_item_id' => $this->inventoryItem("Item {$n}", 'kg', 1.00)->id, 'quantity' => '1'])->all();
        $this->post(route('purchases.store'), $this->form(['items' => $items]))->assertSessionHasNoErrors();
        $this->post(route('purchases.store'), $this->form(['items' => [$row(['quantity' => '1000000'])]]))->assertSessionHasNoErrors();
        $this->assertSame([50, 1], Purchase::with('items')->orderBy('id')->get()->map(fn ($order) => $order->items->count())->all());
    }

    // CHARACTERIZATION of an existing inconsistency (found in stage M2-B2, not
    // fixed): the form keeps row keys after "Remove", so keys can have gaps.
    // Field-rule messages number a row by its key + 1 (Laravel's :position),
    // while the inventory checks count the rows. The same single row is
    // "Item 6" in one message and "Item 1" in the other.
    public function test_characterization_field_rule_messages_number_rows_by_key_not_by_count(): void
    {
        $this->assertStoreErrors($this->form(['items' => [5 => ['inventory_item_id' => $this->chicken->id, 'quantity' => '0']]]), [
            'items.5.quantity' => ['Item 6: the quantity must be greater than zero.'],
        ]);

        $this->assertStoreErrors($this->form(['items' => [5 => ['inventory_item_id' => '', 'quantity' => '1']]]), [
            'items.5.inventory_item_id' => ['Item 1: choose an inventory item, or remove this row.'],
        ]);
    }

    // ---------- Item rows (second stage: checks against the inventory) ----------

    public function test_inventory_checks_run_only_after_the_field_rules_pass(): void
    {
        $crates = $this->inventoryItem('Crates', 'box', 4.00);
        $rows = [
            ['inventory_item_id' => '', 'quantity' => '1'],
            ['inventory_item_id' => $this->chicken->id, 'quantity' => '1'],
            ['inventory_item_id' => $this->chicken->id, 'quantity' => '2'],
            ['inventory_item_id' => $crates->id, 'quantity' => '1'],
            ['inventory_item_id' => $this->buns->id, 'quantity' => '1.5'],
        ];

        // A field rule fails, so none of the inventory checks have run yet
        $this->assertStoreErrors($this->form(['supplier_id' => '', 'items' => $rows]), [
            'supplier_id' => ['Please select a supplier.'],
        ]);

        // Once the fields are valid, every row is checked against the inventory
        $this->assertStoreErrors($this->form(['items' => $rows]), [
            'items.0.inventory_item_id' => ['Item 1: choose an inventory item, or remove this row.'],
            'items.2.inventory_item_id' => ['Item 3: “Chicken” is already item 2 of this order. Change that quantity instead.'],
            'items.3.inventory_item_id' => ['Item 4: “Crates” is stocked in box, which purchase orders do not support.'],
            'items.4.quantity' => ['Item 5: “Burger Buns” is counted in pieces, so enter a whole number.'],
        ]);

        $this->assertSame(0, Purchase::count());
    }

    // ---------- Editing ----------

    public function test_a_failed_edit_goes_back_to_the_edit_form_and_changes_nothing(): void
    {
        $order = $this->placeOrder();
        $line = $order->items->sole();

        $this->from(route('purchases.edit', $order))
            ->putFromEditForm($order, $this->form([
                'supplier_id' => '',
                'notes' => 'Changed',
                'items' => [['id' => $line->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '0']],
            ]))
            ->assertRedirect(route('purchases.edit', $order))
            ->assertSessionHasInput('notes', 'Changed');

        $this->assertSame([
            'supplier_id' => ['Please select a supplier.'],
            'items.0.quantity' => ['Item 1: the quantity must be greater than zero.'],
        ], $this->errors());

        $order->refresh();
        $this->assertSame($this->supplier->id, $order->supplier_id);
        $this->assertSame('Deliver before 9am', $order->notes);
        $this->assertSame('2.00', $order->items->sole()->quantity);
    }

    public function test_approved_orders_keep_their_supplier_and_items_even_when_the_form_fails(): void
    {
        $order = $this->placeOrder();
        $order->forceFill(['approval_status' => 'approved'])->save();

        // Only the notes are checked: the supplier stays the order's own and
        // the items are not read at all
        $this->from(route('purchases.edit', $order))
            ->putFromEditForm($order, [
                'supplier_id' => $this->otherSupplier->id,
                'notes' => str_repeat('n', 2001),
                'items' => 'not even rows',
            ])
            ->assertRedirect(route('purchases.edit', $order));

        $this->assertSame(['notes' => ['The notes field must not be greater than 2000 characters.']], $this->errors());

        // The form gets the order's own supplier back, not the one sent
        $this->assertSame($this->supplier->id, session()->getOldInput('supplier_id'));
        $this->assertSame('not even rows', session()->getOldInput('items'));

        $order->refresh();
        $this->assertSame($this->supplier->id, $order->supplier_id);
        $this->assertSame('Deliver before 9am', $order->notes);
    }

    public function test_orders_that_added_stock_keep_their_items_but_still_need_a_supplier(): void
    {
        $order = $this->placeOrder();
        $order->forceFill(['status' => 'received', 'stock_added_at' => now()])->save();

        $this->from(route('purchases.edit', $order))
            ->putFromEditForm($order, ['supplier_id' => '', 'items' => 'not even rows'])
            ->assertRedirect(route('purchases.edit', $order));

        $this->assertSame(['supplier_id' => ['Please select a supplier.']], $this->errors());
        $this->assertNull(session()->getOldInput('supplier_id'));
        $this->assertSame($this->supplier->id, $order->fresh()->supplier_id);
    }

    // ---------- What comes before validation ----------

    public function test_a_missing_order_is_not_found_before_its_form_is_checked(): void
    {
        $invalid = ['supplier_id' => '', 'items' => 'not even rows', 'notes' => str_repeat('n', 2001)];

        $this->actingAs($this->staff)->put(route('purchases.update', 99999), $invalid)->assertNotFound();
        $this->assertSame([], $this->errors());

        $this->putJson(route('purchases.update', 99999), $invalid)->assertNotFound();
    }

    public function test_only_staff_and_admins_reach_the_validation(): void
    {
        $order = $this->placeOrder();
        $supplierUser = User::where('role', 'supplier')->where('supplier_id', $this->supplier->id)->firstOrFail();
        $invalid = ['supplier_id' => '', 'items' => 'not even rows'];

        $this->actingAs($supplierUser)->post(route('purchases.store'), $invalid)->assertForbidden();
        $this->put(route('purchases.update', $order), $invalid)->assertForbidden();
        $this->assertSame([], $this->errors());

        auth()->logout();
        $this->post(route('purchases.store'), $invalid)->assertRedirect(route('login'));
        $this->assertSame([], $this->errors());

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post(route('purchases.store'), $this->form())->assertSessionHasNoErrors();
        $this->assertSame(2, Purchase::count());
    }

    public function test_json_requests_get_the_same_errors(): void
    {
        $order = $this->placeOrder();

        $this->postJson(route('purchases.store'), $this->form(['supplier_id' => '', 'items' => [['inventory_item_id' => $this->chicken->id, 'quantity' => '0']]]))
            ->assertStatus(422)
            ->assertExactJson([
                'message' => 'Please select a supplier. (and 1 more error)',
                'errors' => [
                    'supplier_id' => ['Please select a supplier.'],
                    'items.0.quantity' => ['Item 1: the quantity must be greater than zero.'],
                ],
            ]);

        $this->putJson(route('purchases.update', $order), $this->form(['version' => $this->editFormVersion($order), 'items' => [
            ['inventory_item_id' => $this->chicken->id, 'quantity' => '1'],
            ['inventory_item_id' => $this->chicken->id, 'quantity' => '1'],
        ]]))
            ->assertStatus(422)
            ->assertExactJson([
                'message' => 'Item 2: “Chicken” is already item 1 of this order. Change that quantity instead.',
                'errors' => [
                    'items.1.inventory_item_id' => ['Item 2: “Chicken” is already item 1 of this order. Change that quantity instead.'],
                ],
            ]);
    }
}
