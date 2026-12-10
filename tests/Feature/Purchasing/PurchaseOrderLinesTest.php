<?php

namespace Tests\Feature\Purchasing;

use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPurchaseOrders;
use Tests\Concerns\ReadsOrderVersions;
use Tests\TestCase;

// Pins how purchase order lines are checked, priced, saved and compared,
// for the paths the other purchase tests do not reach. Written before the
// line handling moved out of PurchaseController (stage M2-B3).
class PurchaseOrderLinesTest extends TestCase
{
    use CreatesPurchaseOrders;
    use ReadsOrderVersions;
    use RefreshDatabase;

    private User $staff;
    private Supplier $supplier;
    private User $supplierUser;
    private InventoryItem $chicken;
    private InventoryItem $tomatoes;
    private InventoryItem $oil;
    private InventoryItem $buns;
    private InventoryItem $crates;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => 'staff']);
        $this->supplier = Supplier::create(['name' => 'Example Food Supplier']);
        $this->supplierUser = $this->supplierPortalAccount($this->supplier);
        $this->chicken = $this->inventoryItem('Chicken', 'kg', 13.00);
        $this->tomatoes = $this->inventoryItem('Tomato', 'kg', 7.00);
        $this->oil = $this->inventoryItem('Cooking Oil', 'litre', 6.80);
        $this->buns = $this->inventoryItem('Burger Buns', 'pcs', 0.55);
        $this->crates = $this->inventoryItem('Crates', 'box', 4.00);
    }

    private function inventoryItem(string $name, string $unit, float $price): InventoryItem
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

    private function form(array $rows, array $overrides = []): array
    {
        return array_merge(['supplier_id' => $this->supplier->id, 'notes' => 'Deliver before 9am', 'items' => $rows], $overrides);
    }

    private function placeOrder(array $rows): Purchase
    {
        $this->actingAs($this->staff)->post(route('purchases.store'), $this->form($rows))->assertSessionHasNoErrors();

        return Purchase::with('items')->latest('id')->firstOrFail();
    }

    private function errors(): array
    {
        return session('errors')?->getBag('default')->toArray() ?? [];
    }

    // Messages of the supplier's notifications with this title, oldest first
    private function supplierMessages(string $title): array
    {
        return $this->supplierUser->notifications()->where('data->title', $title)->oldest()->get()
            ->map(fn ($notification) => $notification->data['message'])->all();
    }

    // ---------- Checks on each row ----------

    public function test_lines_already_on_the_order_keep_their_unit_and_price_without_the_new_item_checks(): void
    {
        $order = $this->placeOrder([
            ['inventory_item_id' => $this->chicken->id, 'quantity' => '2'],
            ['inventory_item_id' => $this->buns->id, 'quantity' => '10'],
        ]);
        [$chickenLine, $bunsLine] = $order->items->all();

        // Chicken is now stocked in an unsupported unit and has no price
        $this->chicken->forceFill(['unit' => 'box', 'unit_price' => 0])->save();

        // As a new item it is refused, at the first failing check (the unit)
        $this->post(route('purchases.store'), $this->form([['inventory_item_id' => $this->chicken->id, 'quantity' => '1']]))
            ->assertSessionHasErrors();
        $this->assertSame(['items.0.inventory_item_id' => ['Item 1: “Chicken” is stocked in box, which purchase orders do not support.']], $this->errors());

        // On its existing line it keeps the unit and price it was ordered at
        $this->putFromEditForm($order, $this->form([
            ['id' => $chickenLine->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '3'],
            ['id' => $bunsLine->id, 'inventory_item_id' => $this->buns->id, 'quantity' => '10'],
        ]))->assertSessionHasNoErrors();

        $line = $chickenLine->fresh();
        $this->assertSame(['kg', '13.00', '3.00', '39.00'], [$line->unit, $line->unit_price, $line->quantity, $line->subtotal]);
        $this->assertSame('44.50', $order->fresh()->total_cost);   // 39.00 + 10 × 0.55

        // Existing lines in pieces still need whole numbers
        $this->putFromEditForm($order, $this->form([
            ['id' => $chickenLine->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '3'],
            ['id' => $bunsLine->id, 'inventory_item_id' => $this->buns->id, 'quantity' => '2.5'],
        ]))->assertSessionHasErrors();
        $this->assertSame(['items.1.quantity' => ['Item 2: “Burger Buns” is counted in pieces, so enter a whole number.']], $this->errors());
        $this->assertSame('10.00', $bunsLine->fresh()->quantity);
    }

    public function test_each_row_reports_only_its_first_problem_and_duplicates_point_to_the_first_row(): void
    {
        $this->actingAs($this->staff)->post(route('purchases.store'), $this->form([
            ['inventory_item_id' => $this->crates->id, 'quantity' => '1'],
            ['inventory_item_id' => $this->crates->id, 'quantity' => '1'],
            ['inventory_item_id' => $this->buns->id, 'quantity' => '1.5'],
            ['inventory_item_id' => $this->buns->id, 'quantity' => '1.5'],
            ['inventory_item_id' => '', 'quantity' => '1'],
        ]))->assertSessionHasErrors();

        $this->assertSame([
            'items.0.inventory_item_id' => ['Item 1: “Crates” is stocked in box, which purchase orders do not support.'],
            'items.1.inventory_item_id' => ['Item 2: “Crates” is already item 1 of this order. Change that quantity instead.'],
            'items.2.quantity' => ['Item 3: “Burger Buns” is counted in pieces, so enter a whole number.'],
            'items.3.inventory_item_id' => ['Item 4: “Burger Buns” is already item 3 of this order. Change that quantity instead.'],
            'items.4.inventory_item_id' => ['Item 5: choose an inventory item, or remove this row.'],
        ], $this->errors());

        $this->assertSame(0, Purchase::count());
    }

    public function test_the_order_total_is_only_checked_once_every_row_is_valid(): void
    {
        $wagyu = $this->inventoryItem('Wagyu', 'kg', 100.00);
        $huge = ['inventory_item_id' => $wagyu->id, 'quantity' => '1000000'];   // RM 100,000,000.00

        $this->actingAs($this->staff)->post(route('purchases.store'), $this->form([$huge, ['inventory_item_id' => '', 'quantity' => '1']]))
            ->assertSessionHasErrors();
        $this->assertSame(['items.1.inventory_item_id' => ['Item 2: choose an inventory item, or remove this row.']], $this->errors());

        $this->post(route('purchases.store'), $this->form([$huge]))->assertSessionHasErrors();
        $this->assertSame(['items' => ['The order total is too large. Please check the quantities.']], $this->errors());

        $this->assertSame(0, Purchase::count());
    }

    // ---------- Older lines ----------

    public function test_unpriced_older_lines_keep_the_order_unpriced(): void
    {
        $order = $this->orderWithItems(
            ['supplier_id' => $this->supplier->id, 'status' => 'pending', 'approval_status' => null],
            [
                ['inventory_item_id' => null, 'item_name' => 'Old spice mix', 'quantity' => 2, 'unit' => 'kg', 'unit_price' => null],
                ['inventory_item_id' => $this->chicken->id, 'item_name' => 'Chicken', 'quantity' => 1, 'unit' => 'kg', 'unit_price' => 13.00],
            ]
        );
        [$spice, $chicken] = $order->items->all();
        $this->assertNull($order->total_cost);

        $this->actingAs($this->staff)->putFromEditForm($order, $this->form([
            ['id' => $spice->id, 'inventory_item_id' => '', 'quantity' => '3'],
            ['id' => $chicken->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '2'],
        ]))->assertSessionHasNoErrors();

        $spice->refresh();
        $this->assertSame(['Old spice mix', null, '3.00', null, null], [$spice->item_name, $spice->inventory_item_id, $spice->quantity, $spice->unit_price, $spice->subtotal]);
        $this->assertSame('26.00', $chicken->fresh()->subtotal);
        $this->assertNull($order->fresh()->total_cost);
    }

    public function test_a_linked_line_needs_an_item_and_an_unlinked_line_can_be_linked_again(): void
    {
        $order = $this->orderWithItems(
            ['supplier_id' => $this->supplier->id, 'status' => 'pending', 'approval_status' => null],
            [
                ['inventory_item_id' => $this->chicken->id, 'item_name' => 'Chicken', 'quantity' => 1, 'unit' => 'kg', 'unit_price' => 13.00],
                ['inventory_item_id' => null, 'item_name' => 'Old cooking oil', 'quantity' => 2, 'unit' => 'litres', 'unit_price' => 5.00],
            ]
        );
        [$chicken, $old] = $order->items->all();

        // A line linked to inventory cannot be left without an item
        $this->actingAs($this->staff)->putFromEditForm($order, $this->form([
            ['id' => $chicken->id, 'inventory_item_id' => '', 'quantity' => '1'],
            ['id' => $old->id, 'inventory_item_id' => '', 'quantity' => '2'],
        ]))->assertSessionHasErrors();
        $this->assertSame(['items.0.inventory_item_id' => ['Item 1: choose an inventory item, or remove this row.']], $this->errors());

        // An unlinked line given an item takes that item's current product and price
        $this->putFromEditForm($order, $this->form([
            ['id' => $chicken->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '1'],
            ['id' => $old->id, 'inventory_item_id' => $this->oil->id, 'quantity' => '2'],
        ]))->assertSessionHasNoErrors();

        $old->refresh();
        $this->assertSame([$this->oil->id, 'Cooking Oil', 'litres', '6.80', '13.60'], [$old->inventory_item_id, $old->item_name, $old->unit, $old->unit_price, $old->subtotal]);
        $this->assertSame('26.60', $order->fresh()->total_cost);
    }

    // ---------- Saving lines and telling whether they changed ----------

    public function test_kept_rows_are_updated_new_rows_added_and_missing_rows_deleted(): void
    {
        $order = $this->placeOrder([
            ['inventory_item_id' => $this->chicken->id, 'quantity' => '2'],
            ['inventory_item_id' => $this->tomatoes->id, 'quantity' => '1'],
            ['inventory_item_id' => $this->oil->id, 'quantity' => '1'],
        ]);
        [$chicken, $tomato, $oil] = $order->items->all();

        // Rows sent in another order, tomato removed, buns added
        $this->putFromEditForm($order, $this->form([
            ['inventory_item_id' => $this->buns->id, 'quantity' => '12'],
            ['id' => $oil->id, 'inventory_item_id' => $this->oil->id, 'quantity' => '2'],
            ['id' => $chicken->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '2'],
        ]))->assertSessionHasNoErrors();

        $lines = PurchaseItem::where('purchase_id', $order->id)->orderBy('id')->get();
        $this->assertSame([$chicken->id, $oil->id], $lines->take(2)->pluck('id')->all());
        $this->assertGreaterThan($oil->id, $lines->last()->id);
        $this->assertSame(['Chicken', 'Cooking Oil', 'Burger Buns'], $lines->pluck('item_name')->all());
        $this->assertSame(['2.00', '2.00', '12.00'], $lines->pluck('quantity')->all());
        $this->assertModelMissing($tomato);
        $this->assertSame('46.20', $order->fresh()->total_cost);   // 26.00 + 13.60 + 6.60
    }

    public function test_a_waiting_order_tells_the_supplier_only_when_its_items_really_change(): void
    {
        $order = $this->placeOrder([
            ['inventory_item_id' => $this->chicken->id, 'quantity' => '2'],
            ['inventory_item_id' => $this->oil->id, 'quantity' => '1.5'],
        ]);
        [$chicken, $oil] = $order->items->all();
        $updated = "Purchase order {$order->po_number} updated.";

        // Rows in another order and quantities written differently: no change
        $this->putFromEditForm($order, $this->form([
            ['id' => $oil->id, 'inventory_item_id' => $this->oil->id, 'quantity' => '1.50'],
            ['id' => $chicken->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '2.0'],
        ]))->assertSessionHas('success', $updated);

        // The same item and quantity on a new row instead of the old one: no change
        $this->putFromEditForm($order, $this->form([
            ['inventory_item_id' => $this->chicken->id, 'quantity' => '2'],
            ['id' => $oil->id, 'inventory_item_id' => $this->oil->id, 'quantity' => '1.5'],
        ]))->assertSessionHas('success', $updated);
        $this->assertModelMissing($chicken);
        $newChicken = PurchaseItem::where('purchase_id', $order->id)->where('item_name', 'Chicken')->sole();

        // Only the notes: no change to the items
        $this->putFromEditForm($order, $this->form([
            ['id' => $newChicken->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '2'],
            ['id' => $oil->id, 'inventory_item_id' => $this->oil->id, 'quantity' => '1.5'],
        ], ['notes' => 'Back door']))->assertSessionHas('success', $updated);

        $this->assertSame([], $this->supplierMessages('Purchase order updated'));

        // A new quantity is a change, and the supplier sees the saved items
        $this->putFromEditForm($order, $this->form([
            ['id' => $newChicken->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '3'],
            ['id' => $oil->id, 'inventory_item_id' => $this->oil->id, 'quantity' => '1.5'],
        ]))->assertSessionHas('success', $updated);

        $this->assertSame(
            ["Purchase Order {$order->po_number} was updated and is waiting for your response. Cooking Oil 1.5 L, Chicken 3 kg, total RM 49.20."],
            $this->supplierMessages('Purchase order updated')
        );
    }

    public function test_a_rejected_order_goes_back_to_the_supplier_only_when_something_changes(): void
    {
        $order = $this->placeOrder([
            ['inventory_item_id' => $this->chicken->id, 'quantity' => '2'],
            ['inventory_item_id' => $this->oil->id, 'quantity' => '1.5'],
        ]);
        [$chicken, $oil] = $order->items->all();
        $order->forceFill(['approval_status' => 'rejected', 'rejection_reason' => 'No oil this week'])->save();

        // Rows in another order: nothing changed, so it stays rejected
        $this->putFromEditForm($order, $this->form([
            ['id' => $oil->id, 'inventory_item_id' => $this->oil->id, 'quantity' => '1.5'],
            ['id' => $chicken->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '2'],
        ]))->assertSessionHas('success', "Purchase order {$order->po_number} updated.");
        $this->assertSame(['rejected', 'No oil this week'], [$order->fresh()->approval_status, $order->fresh()->rejection_reason]);

        // Another item at the same quantity is a change: sent back for approval
        $this->putFromEditForm($order, $this->form([
            ['id' => $oil->id, 'inventory_item_id' => $this->tomatoes->id, 'quantity' => '1.5'],
            ['id' => $chicken->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '2'],
        ]))->assertSessionHas('success', "Purchase order {$order->po_number} updated and sent back to Example Food Supplier for approval.");

        $order->refresh();
        $this->assertSame(['pending', null], [$order->approval_status, $order->rejection_reason]);
        $this->assertSame(['Chicken', 'Tomato'], $order->items->pluck('item_name')->all());
        $this->assertSame('36.50', $order->total_cost);   // 26.00 + 1.5 × 7.00
    }
}
