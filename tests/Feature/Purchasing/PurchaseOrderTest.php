<?php

namespace Tests\Feature\Purchasing;

use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreatesPurchaseOrders;
use Tests\Concerns\ReadsOrderVersions;
use Tests\Concerns\EditsInventoryItems;
use Tests\TestCase;

class PurchaseOrderTest extends TestCase
{
    use CreatesPurchaseOrders;
    use ReadsOrderVersions;
    use EditsInventoryItems;
    use RefreshDatabase;

    private User $staff;
    private Supplier $supplier;
    private User $supplierUser;
    private InventoryItem $chicken;
    private InventoryItem $tomatoes;
    private InventoryItem $oil;
    private InventoryItem $buns;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => 'staff']);
        $this->supplier = Supplier::create(['name' => 'Example Food Supplier']);
        // New orders need a supplier who can approve them in the portal
        $this->supplierUser = $this->supplierPortalAccount($this->supplier);
        $this->chicken = $this->inventoryItem('Chicken', 'kg', 13.00, 5);
        $this->tomatoes = $this->inventoryItem('Tomato', 'kg', 7.00, 4);
        $this->oil = $this->inventoryItem('Cooking Oil', 'litre', 6.80, 10);
        $this->buns = $this->inventoryItem('Burger Buns', 'pcs', 0.55, 100);
    }

    private function inventoryItem(string $name, string $unit, float $price, float $quantity): InventoryItem
    {
        return InventoryItem::create([
            'item_name' => $name,
            'category' => 'Food',
            'unit' => $unit,
            'quantity' => $quantity,
            'minimum_stock' => 1,
            'unit_price' => $price,
        ]);
    }

    // What the order form sends: a supplier, notes and item rows
    private function orderForm(array $rows, array $overrides = []): array
    {
        return array_merge([
            'supplier_id' => $this->supplier->id,
            'notes' => 'Deliver before 9am',
            'items' => $rows,
        ], $overrides);
    }

    private function createOrder(array $rows): Purchase
    {
        $this->actingAs($this->staff)
            ->post(route('purchases.store'), $this->orderForm($rows))
            ->assertSessionHasNoErrors();

        return Purchase::with('items')->latest('id')->firstOrFail();
    }

    // The supplier approves the order in the portal (required before it can be
    // ordered or received); staff are signed in again afterwards
    private function approveAsSupplier(Purchase $order): void
    {
        $this->actingAs($this->supplierUser)
            ->patch(route('supplier.orders.approve', $order), $this->supplierDecision($order))
            ->assertSessionHas('success');

        $this->actingAs($this->staff);
    }

    private function chickenAndTomato(): array
    {
        return [
            ['inventory_item_id' => $this->chicken->id, 'quantity' => '2'],
            ['inventory_item_id' => $this->tomatoes->id, 'quantity' => '3'],
        ];
    }

    // ---------- The form ----------

    public function test_the_form_shows_saved_prices_and_read_only_totals_and_date(): void
    {
        $response = $this->actingAs($this->staff)->get(route('purchases.create'))->assertOk();
        $form = $response->getContent();

        // Every item brings its own saved unit price and unit
        $catalogue = $response->viewData('itemCatalogue');
        $this->assertSame(13.0, $catalogue[$this->chicken->id]['price']);
        $this->assertSame('kg', $catalogue[$this->chicken->id]['unit']);
        $this->assertSame(7.0, $catalogue[$this->tomatoes->id]['price']);
        $this->assertSame('L', $catalogue[$this->oil->id]['unit']);
        $this->assertTrue($catalogue[$this->buns->id]['whole']);
        $response->assertSee('Chicken — RM 13.00/kg')->assertSee('Tomato — RM 7.00/kg');

        $response->assertSeeInOrder(['Supplier information', 'Order items', 'Grand total', 'Order details', 'Create Purchase Order', 'Cancel'])
            ->assertSee('Add Another Item')
            ->assertSee('data-po-template', false)
            ->assertSee(today()->format('d M Y'))
            ->assertSee('Today · set automatically');

        // Prices, totals, the date and the status are never form inputs
        foreach (['unit_price', 'subtotal', 'total_cost', 'purchase_date', 'status', 'item_name', 'expiry_date'] as $field) {
            $this->assertDoesNotMatchRegularExpression('/name="[^"]*' . $field . '[^"]*"/', $form, "{$field} must not be an input");
        }
        $this->assertStringNotContainsString('type="date"', $form);
    }

    public function test_reorder_link_prefills_the_inventory_item(): void
    {
        $this->actingAs($this->staff)
            ->get(route('purchases.create', ['inventory_item_id' => $this->chicken->id]))
            ->assertOk()
            ->assertViewHas('rows', [['id' => null, 'inventory_item_id' => $this->chicken->id, 'quantity' => null]])
            ->assertSee('RM 13.00 / kg');
    }

    // ---------- Create ----------

    public function test_staff_create_one_order_with_several_items_priced_from_the_database(): void
    {
        $this->travelTo(Carbon::parse('2026-10-16 10:00'));

        // Prices, subtotals, totals, the date and statuses sent by the browser are ignored
        $this->actingAs($this->staff)->post(route('purchases.store'), $this->orderForm([
            ['inventory_item_id' => $this->chicken->id, 'quantity' => '2', 'unit_price' => '0.01', 'subtotal' => '0.02', 'unit' => 'g'],
            ['inventory_item_id' => $this->tomatoes->id, 'quantity' => '3', 'unit_price' => '1'],
            ['inventory_item_id' => $this->oil->id, 'quantity' => '5'],
        ], [
            'total_cost' => '1.00',
            'grand_total' => '1.00',
            'purchase_date' => '2020-01-01',
            'status' => 'received',
            'approval_status' => 'approved',
        ]))->assertRedirect(route('purchases.index'))
            ->assertSessionHas('success');

        $order = Purchase::with('items')->sole();
        $lines = $order->items;

        $this->assertCount(3, $lines);
        $this->assertSame(['Chicken', 'Tomato', 'Cooking Oil'], $lines->pluck('item_name')->all());
        $this->assertSame(['2.00', '3.00', '5.00'], $lines->pluck('quantity')->all());
        $this->assertSame(['kg', 'kg', 'litres'], $lines->pluck('unit')->all());
        $this->assertSame(['13.00', '7.00', '6.80'], $lines->pluck('unit_price')->all());
        $this->assertSame(['26.00', '21.00', '34.00'], $lines->pluck('subtotal')->all());
        $this->assertSame('81.00', $order->total_cost);                     // 26 + 21 + 34

        $this->assertSame('2026-10-16', $order->purchase_date->toDateString());
        $this->assertSame('pending', $order->status);
        $this->assertSame('pending', $order->approval_status);
        $this->assertSame('Deliver before 9am', $order->notes);
        $this->assertTrue($order->supplier->is($this->supplier));
        $this->assertMatchesRegularExpression('/^PO-\d{4}-\d{5}$/', $order->po_number);

        // Creating an order never changes stock
        $this->assertSame('5.00', $this->chicken->fresh()->quantity);
        $this->assertNull($order->stock_added_at);
    }

    public function test_purchase_order_numbers_are_unique(): void
    {
        $this->createOrder($this->chickenAndTomato());
        $this->createOrder($this->chickenAndTomato());

        $numbers = Purchase::pluck('po_number');

        $this->assertCount(2, $numbers);
        $this->assertCount(2, $numbers->unique());
    }

    public function test_item_rows_are_validated(): void
    {
        $free = $this->inventoryItem('Free sample', 'kg', 0, 1);

        $this->actingAs($this->staff)->post(route('purchases.store'), $this->orderForm([]))
            ->assertSessionHasErrors(['items' => 'Add at least one item to the order.']);

        $this->post(route('purchases.store'), $this->orderForm([
            ['inventory_item_id' => '', 'quantity' => '1'],
            ['inventory_item_id' => $this->chicken->id, 'quantity' => '0'],
            ['inventory_item_id' => 99999, 'quantity' => '1'],
            ['inventory_item_id' => $this->tomatoes->id, 'quantity' => 'lots'],
        ], ['supplier_id' => '']))->assertSessionHasErrors([
            'supplier_id',
            'items.1.quantity' => 'Item 2: the quantity must be greater than zero.',
            'items.2.inventory_item_id' => 'Item 3: the selected inventory item no longer exists.',
            'items.3.quantity' => 'Item 4: the quantity must be a number.',
        ]);

        $this->post(route('purchases.store'), $this->orderForm([
            ['inventory_item_id' => '', 'quantity' => '1'],
            ['inventory_item_id' => $this->chicken->id, 'quantity' => '1'],
            ['inventory_item_id' => $this->chicken->id, 'quantity' => '2'],
            ['inventory_item_id' => $this->buns->id, 'quantity' => '2.5'],
            ['inventory_item_id' => $free->id, 'quantity' => '1'],
        ]))->assertSessionHasErrors([
            'items.0.inventory_item_id' => 'Item 1: choose an inventory item, or remove this row.',
            'items.2.inventory_item_id' => 'Item 3: “Chicken” is already item 2 of this order. Change that quantity instead.',
            'items.3.quantity' => 'Item 4: “Burger Buns” is counted in pieces, so enter a whole number.',
            'items.4.inventory_item_id' => 'Item 5: “Free sample” has no unit price. Set its price in Food & Beverage Inventory first.',
        ]);

        $this->assertSame(0, Purchase::count());
    }

    public function test_removed_rows_can_leave_gaps_in_the_row_numbers(): void
    {
        // The browser's "Remove" leaves gaps, e.g. rows 0 and 3 only
        $order = $this->createOrder([
            0 => ['inventory_item_id' => $this->chicken->id, 'quantity' => '1.5'],
            3 => ['inventory_item_id' => $this->buns->id, 'quantity' => '24'],
        ]);

        $this->assertSame(['Chicken', 'Burger Buns'], $order->items->pluck('item_name')->all());
        $this->assertSame('32.70', $order->total_cost);    // 1.5 × 13.00 + 24 × 0.55
    }

    // ---------- Prices stay as ordered ----------

    public function test_later_inventory_price_changes_never_alter_an_order(): void
    {
        $order = $this->createOrder($this->chickenAndTomato());

        $this->actingAs($this->staff)->put(route('inventory.update', $this->chicken->id), $this->inventoryEditForm($this->chicken, [
            'item_name' => 'Chicken', 'category' => 'Food', 'unit' => 'kg', 'quantity' => 5, 'minimum_stock' => 1, 'unit_price' => 20,
        ]))->assertSessionHasNoErrors();

        $order->refresh()->load('items');
        $this->assertSame('13.00', $order->items->first()->unit_price);
        $this->assertSame('47.00', $order->total_cost);

        $this->get(route('purchases.show', $order))->assertSee('RM 47.00')->assertDontSee('RM 20.00');
    }

    public function test_editing_keeps_original_prices_prices_new_items_today_and_never_moves_the_date(): void
    {
        $this->travelTo(Carbon::parse('2026-10-10 09:00'));
        $order = $this->createOrder($this->chickenAndTomato());
        $chickenLine = $order->items->first();

        $this->travelTo(Carbon::parse('2026-10-16 09:00'));
        $this->chicken->update(['unit_price' => 20]);
        $this->oil->update(['unit_price' => 7.00]);

        $this->get(route('purchases.edit', $order))
            ->assertOk()
            ->assertSee('10 Oct 2026')
            ->assertSee('Original order date')
            ->assertSee('data-line-price="13.00"', false);

        // Chicken changes quantity, tomato is removed, oil is added
        $this->putFromEditForm($order, $this->orderForm([
            ['id' => $chickenLine->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '3'],
            ['inventory_item_id' => $this->oil->id, 'quantity' => '2', 'unit_price' => '0.01'],
        ], ['purchase_date' => '2026-12-25', 'total_cost' => '1']))->assertRedirect(route('purchases.show', $order));

        $order->refresh()->load('items');
        $this->assertSame(['Chicken', 'Cooking Oil'], $order->items->pluck('item_name')->all());
        $this->assertSame(['13.00', '7.00'], $order->items->pluck('unit_price')->all());   // kept · today's
        $this->assertSame('53.00', $order->total_cost);                                      // 3 × 13 + 2 × 7
        $this->assertSame($chickenLine->id, $order->items->first()->id);
        $this->assertSame('2026-10-10', $order->purchase_date->toDateString());
        $this->assertSame(0, \App\Models\PurchaseItem::where('item_name', 'Tomato')->count());
    }

    // QA-03A: a kept line that is switched to another inventory item takes
    // that item's current price, never the old item's price or a price sent
    // by the browser
    public function test_changing_an_existing_line_to_another_item_uses_that_items_current_price(): void
    {
        // 1. Ordered at Chicken's price of RM 13.00
        $order = $this->createOrder([['inventory_item_id' => $this->chicken->id, 'quantity' => '2']]);
        $line = $order->items->sole();

        $this->assertSame('13.00', $line->unit_price);
        $this->assertSame('26.00', $order->total_cost);

        // 2. Chicken now costs RM 20.00 in Food & Beverage Inventory
        $this->put(route('inventory.update', $this->chicken->id), $this->inventoryEditForm($this->chicken, [
            'item_name' => 'Chicken', 'category' => 'Food', 'unit' => 'kg', 'quantity' => 5, 'minimum_stock' => 1, 'unit_price' => 20,
        ]))->assertSessionHasNoErrors();
        $this->assertSame('20.00', $this->chicken->fresh()->unit_price);

        // 3. The same line is switched to Tomato (RM 7.00), with manipulated
        //    price, subtotal and total values sent by the browser
        $this->putFromEditForm($order, $this->orderForm([
            ['id' => $line->id, 'inventory_item_id' => $this->tomatoes->id, 'quantity' => '3', 'unit_price' => '0.01', 'subtotal' => '0.03'],
        ], ['total_cost' => '1.00', 'subtotal' => '0.03', 'unit_price' => '0.01']))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('purchases.show', $order));

        $order->refresh()->load('items');
        $updated = $order->items->sole();

        // 4. The existing line (same row) now refers to Tomato
        $this->assertSame($line->id, $updated->id);
        $this->assertSame($this->tomatoes->id, $updated->inventory_item_id);
        $this->assertSame('Tomato', $updated->item_name);
        $this->assertSame('kg', $updated->unit);
        $this->assertSame('3.00', $updated->quantity);

        // 5. Tomato's current price, not Chicken's original 13.00 or new 20.00
        $this->assertSame('7.00', $updated->unit_price);

        // 6. Recalculated subtotal and grand total: 3 × 7.00 = 21.00
        $this->assertSame('21.00', $updated->subtotal);
        $this->assertSame('21.00', $order->total_cost);

        // 7. None of the manipulated browser values were saved
        $this->assertNotSame('0.01', $updated->unit_price);
        $this->assertNotSame('0.03', $updated->subtotal);
        $this->assertNotSame('1.00', $order->total_cost);
        $this->assertSame(1, \App\Models\PurchaseItem::where('purchase_id', $order->id)->count());
        $this->assertSame(0, \App\Models\PurchaseItem::whereIn('unit_price', ['13.00', '20.00', '0.01'])->count());

        // Inventory stock is not changed by editing an order
        $this->assertSame('5.00', $this->chicken->fresh()->quantity);
        $this->assertSame('4.00', $this->tomatoes->fresh()->quantity);
    }

    // QA-03B: the purchase date is the server's calendar date in Malaysia
    // (UTC+8), even just after midnight when the UTC date is still the day
    // before. A date sent by the browser is ignored.
    public function test_purchase_date_uses_the_malaysian_calendar_date_near_midnight(): void
    {
        // 1. The application runs on Malaysian time
        $this->assertSame('Asia/Kuala_Lumpur', config('app.timezone'));
        $this->assertSame('Asia/Kuala_Lumpur', date_default_timezone_get());

        // Places an order at a given UTC moment, sending the UTC date as a
        // manipulated purchase_date, and returns the date that was saved
        $orderAt = function (string $utc): string {
            $this->travelTo(Carbon::parse($utc, 'UTC'));

            $this->actingAs($this->staff)->post(route('purchases.store'), $this->orderForm(
                $this->chickenAndTomato(),
                ['purchase_date' => Carbon::parse($utc, 'UTC')->toDateString()],
            ))->assertSessionHasNoErrors()->assertRedirect(route('purchases.index'));

            return Purchase::latest('id')->firstOrFail()->purchase_date->toDateString();
        };

        // 2. 16:30 UTC on 15 Oct is 00:30 on 16 Oct in Malaysia
        $this->travelTo(Carbon::parse('2026-10-15 16:30:00', 'UTC'));
        $this->assertSame('2026-10-16 00:30:00', now()->format('Y-m-d H:i:s'));

        // 6. The create form shows the Malaysian date, not the UTC date
        $this->actingAs($this->staff)->get(route('purchases.create'))
            ->assertOk()
            ->assertSee('16 Oct 2026')
            ->assertDontSee('15 Oct 2026')
            ->assertSee('Today · set automatically');

        // 3-5. Created through the normal form with the UTC date 2026-10-15
        //      posted as purchase_date; the Malaysian date is saved instead
        $this->assertSame('2026-10-16', $orderAt('2026-10-15 16:30:00'));
        $order = Purchase::latest('id')->firstOrFail();
        $this->assertDatabaseHas('purchases', ['id' => $order->id, 'purchase_date' => '2026-10-16']);
        $this->assertDatabaseMissing('purchases', ['purchase_date' => '2026-10-15']);

        // 7. The Malaysian day ends at 16:00 UTC
        $this->assertSame('2026-10-16', $orderAt('2026-10-16 15:59:59'));   // 23:59:59 in Malaysia
        $this->assertSame('2026-10-17', $orderAt('2026-10-16 16:00:00'));   // 00:00:00 in Malaysia
        $this->assertSame(['2026-10-16', '2026-10-16', '2026-10-17'], Purchase::orderBy('id')->get()
            ->map(fn (Purchase $purchase) => $purchase->purchase_date->toDateString())->all());

        // 8. The edit form shows the original date as text, not as an editable field
        $edit = $this->get(route('purchases.edit', $order))
            ->assertOk()
            ->assertSee('16 Oct 2026')
            ->assertSee('Original order date')
            ->getContent();
        $this->assertDoesNotMatchRegularExpression('/name="[^"]*purchase_date[^"]*"/', $edit);
        $this->assertStringNotContainsString('type="date"', $edit);
    }

    public function test_an_order_cannot_take_lines_from_another_order(): void
    {
        $first = $this->createOrder($this->chickenAndTomato());
        $second = $this->createOrder([['inventory_item_id' => $this->oil->id, 'quantity' => '1']]);

        $this->putFromEditForm($second, $this->orderForm([
            ['id' => $first->items->first()->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '9'],
        ]))->assertSessionHasErrors(['items.0.id' => 'Item 1 does not belong to this order.']);

        $this->assertSame('2.00', $first->items->first()->fresh()->quantity);
    }

    // ---------- Read ----------

    public function test_index_lists_orders_with_item_counts_and_searches_items(): void
    {
        $other = Supplier::create(['name' => 'Drinks Co']);
        $order = $this->createOrder([
            ['inventory_item_id' => $this->chicken->id, 'quantity' => '2'],
            ['inventory_item_id' => $this->tomatoes->id, 'quantity' => '3'],
            ['inventory_item_id' => $this->oil->id, 'quantity' => '5'],
        ]);

        foreach (range(1, 10) as $i) {
            $this->orderWithItem(['supplier_id' => $this->supplier->id, 'item_name' => "Batch {$i}", 'unit_price' => 1, 'quantity' => 1]);
        }
        $this->orderWithItem(['supplier_id' => $other->id, 'item_name' => 'Cola', 'status' => 'received', 'purchase_date' => '2026-09-15', 'unit_price' => 1, 'quantity' => 1]);

        $page = $this->actingAs($this->staff)->get(route('purchases.index'))->assertOk();
        $this->assertSame(12, $page->viewData('purchases')->total());
        $this->assertCount(10, $page->viewData('purchases')->items());

        $search = fn (array $query) => collect($this->get(route('purchases.index', $query))->viewData('purchases')->items())->pluck('id')->all();

        $this->assertSame([$order->id], $search(['search' => 'Tomato']));
        $this->assertSame([$order->id], $search(['search' => $order->po_number]));
        $this->assertCount(1, $search(['search' => 'Drinks']));
        $this->assertCount(1, $search(['status' => 'received']));
        $this->assertCount(1, $search(['supplier_id' => $other->id]));
        $this->assertCount(1, $search(['from' => '2026-09-01', 'to' => '2026-09-30']));

        $this->get(route('purchases.index', ['search' => $order->po_number]))
            ->assertSee('Order Number')
            ->assertSee('Purchase Date')
            ->assertSee('Grand Total (RM)')
            ->assertSee('3 items')
            ->assertSee('Chicken, Tomato, Cooking Oil')
            ->assertSee('81.00');
    }

    public function test_view_details_lists_every_item_with_prices_and_the_grand_total(): void
    {
        $order = $this->createOrder($this->chickenAndTomato());

        $this->actingAs($this->staff)->get(route('purchases.show', $order))
            ->assertOk()
            ->assertSee($order->po_number)
            ->assertSee('Example Food Supplier')
            ->assertSee($order->purchase_date->format('d M Y'))
            ->assertSeeInOrder(['Ordered items', 'Chicken', '2', 'kg', '13.00', '26.00', 'Tomato', '3', 'kg', '7.00', '21.00', 'Grand total', 'RM 47.00'])
            ->assertSee('Deliver before 9am')
            ->assertSee('Waiting for Example Food Supplier to approve or reject this order.')
            ->assertSee('It can be marked as ordered or received once the supplier approves it.')
            ->assertDontSee('+2 kg');

        // Once approved, the receiving form previews the stock to be added
        $this->approveAsSupplier($order);

        $this->get(route('purchases.show', $order))
            ->assertOk()
            ->assertSee('+2 kg')
            ->assertSee('+3 kg');
    }

    public function test_spending_is_counted_once_per_order(): void
    {
        $this->createOrder($this->chickenAndTomato());                                    // 47.00
        $this->createOrder([['inventory_item_id' => $this->oil->id, 'quantity' => '5']]);  // 34.00

        $summary = $this->actingAs($this->staff)->get(route('purchases.index'))->viewData('summary');

        $this->assertSame(81.0, $summary['spending']);
        $this->assertSame(0, $summary['unpriced']);
    }

    // ---------- Delivery progress ----------

    public function test_orders_are_marked_as_ordered_and_cancelled_from_the_order_page(): void
    {
        $order = $this->createOrder($this->chickenAndTomato());
        $this->approveAsSupplier($order);

        $this->get(route('purchases.show', $order))
            ->assertSee('Mark as Ordered')
            ->assertSee('Cancel Order');

        $this->patch(route('purchases.ordered', $order))->assertSessionHas('success', "Purchase order {$order->po_number} marked as ordered.");
        $this->assertSame('ordered', $order->fresh()->status);
        $this->patch(route('purchases.ordered', $order))->assertSessionHas('error');

        // The supplier already approved it, so there is no pending request to withdraw
        $this->patch(route('purchases.cancel', $order))
            ->assertSessionHas('success', "Purchase order {$order->po_number} cancelled.");
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->patch(route('purchases.receive', $order))->assertSessionHas('error', "{$order->po_number} is cancelled, so it cannot be received.");
        $this->assertSame('5.00', $this->chicken->fresh()->quantity);
    }

    public function test_purchase_orders_and_their_items_can_be_deleted(): void
    {
        $order = $this->createOrder($this->chickenAndTomato());

        $this->delete(route('purchases.destroy', $order))->assertRedirect(route('purchases.index'));

        $this->assertModelMissing($order);
        $this->assertSame(0, \App\Models\PurchaseItem::count());
    }

    // ---------- Receiving ----------

    public function test_receiving_adds_every_item_to_stock_once(): void
    {
        $order = $this->createOrder([
            ['inventory_item_id' => $this->chicken->id, 'quantity' => '2'],
            ['inventory_item_id' => $this->tomatoes->id, 'quantity' => '3'],
            ['inventory_item_id' => $this->buns->id, 'quantity' => '48'],
        ]);
        $this->approveAsSupplier($order);
        $expiry = now()->addDays(2)->toDateString();

        $this->patch(route('purchases.receive', $order), ['expiry_date' => 'next week'])->assertSessionHasErrors('expiry_date');

        $this->patch(route('purchases.receive', $order), ['expiry_date' => $expiry])
            ->assertSessionHas('success', "Purchase order {$order->po_number} marked as received. Stock added: 2 kg Chicken, 3 kg Tomato, 48 pcs Burger Buns.");

        $this->assertSame('7.00', $this->chicken->fresh()->quantity);
        $this->assertSame('7.00', $this->tomatoes->fresh()->quantity);
        $this->assertSame('148.00', $this->buns->fresh()->quantity);

        $order->refresh()->load('items');
        $this->assertSame('received', $order->status);
        $this->assertNotNull($order->stock_added_at);
        $this->assertSame(['2.00', '3.00', '48.00'], $order->items->pluck('stock_added_quantity')->all());
        $this->assertSame($expiry, $order->expiry_date->toDateString());
        $this->assertSame(3, \App\Models\ActivityLog::where('module', 'inventory')->where('action', 'received')->count());

        // A second receive, or saving the order again, never adds more stock
        $this->patch(route('purchases.receive', $order))->assertSessionHas('error');
        $this->putFromEditForm($order, $this->orderForm([
            ['inventory_item_id' => $this->chicken->id, 'quantity' => '99'],
        ]))->assertSessionHasNoErrors();

        $this->assertSame('7.00', $this->chicken->fresh()->quantity);
        $this->assertCount(3, $order->fresh()->items);
        $this->get(route('purchases.edit', $order))->assertSee('Stock already received');
        $this->delete(route('purchases.destroy', $order))->assertSessionHas('error');
        $this->assertModelExists($order);
    }

    public function test_older_lines_in_grams_are_converted_and_incompatible_units_block_receiving(): void
    {
        $grams = $this->orderWithItem([
            'supplier_id' => $this->supplier->id, 'inventory_item_id' => $this->chicken->id,
            'item_name' => 'Chicken', 'quantity' => 500, 'unit' => 'g', 'unit_price' => 0.02, 'status' => 'ordered',
            'approval_status' => 'approved',
        ]);
        $boxes = $this->orderWithItem([
            'supplier_id' => $this->supplier->id, 'inventory_item_id' => $this->chicken->id,
            'item_name' => 'Chicken', 'quantity' => 2, 'unit' => 'boxes', 'unit_price' => 10, 'status' => 'ordered',
            'approval_status' => 'approved',
        ]);

        $this->actingAs($this->staff)->patch(route('purchases.receive', $grams))->assertSessionHas('success');
        $this->assertSame('5.50', $this->chicken->fresh()->quantity);

        $this->patch(route('purchases.receive', $boxes))
            ->assertSessionHas('error', "{$boxes->po_number} has “Chicken” ordered in boxes, but it is stocked in kg. Edit the order before receiving it.");
        $this->assertSame('ordered', $boxes->fresh()->status);
        $this->assertSame('5.50', $this->chicken->fresh()->quantity);
    }

    // ---------- Older orders ----------

    public function test_older_single_item_orders_still_open_edit_and_receive(): void
    {
        // As copied by the migration: one line, old price kept
        $older = $this->orderWithItem([
            'supplier_id' => $this->supplier->id, 'inventory_item_id' => $this->chicken->id,
            'item_name' => 'Fresh whole chicken', 'quantity' => 10, 'unit' => 'kg', 'unit_price' => 9.20,
            'status' => 'ordered', 'purchase_date' => '2026-09-01', 'approval_status' => null,
        ]);

        $this->actingAs($this->staff)->get(route('purchases.index'))->assertSee($older->po_number)->assertSee('92.00');
        $this->get(route('purchases.show', $older))->assertOk()->assertSee('Fresh whole chicken')->assertSee('RM 92.00');
        $this->get(route('purchases.edit', $older))->assertOk()->assertSee('data-line-price="9.20"', false);

        // Same item, new quantity: keeps its product name and price
        $this->putFromEditForm($older, $this->orderForm([
            ['id' => $older->items->first()->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '12'],
        ]))->assertSessionHasNoErrors();

        $older->refresh()->load('items');
        $this->assertSame('Fresh whole chicken', $older->items->first()->item_name);
        $this->assertSame('110.40', $older->total_cost);     // 12 × 9.20
        $this->assertSame('2026-09-01', $older->purchase_date->toDateString());

        $this->patch(route('purchases.receive', $older))->assertSessionHas('success');
        $this->assertSame('17.00', $this->chicken->fresh()->quantity);
    }

    public function test_deleting_an_inventory_item_keeps_its_order_lines(): void
    {
        $order = $this->createOrder($this->chickenAndTomato());

        $this->delete(route('inventory.destroy', $this->tomatoes->id))->assertRedirect(route('inventory.index'));

        $line = $order->items->last()->fresh();
        $this->assertNull($line->inventory_item_id);
        $this->assertSame('Tomato', $line->item_name);
        $this->assertSame('21.00', $line->subtotal);

        // It still opens and can be edited, keeping the unlinked line
        $this->get(route('purchases.show', $order))->assertOk()->assertSee('Not linked to inventory');
        $this->get(route('purchases.edit', $order))->assertOk()->assertSee('Not linked · Tomato');

        $this->putFromEditForm($order, $this->orderForm([
            ['id' => $order->items->first()->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '2'],
            ['id' => $line->id, 'inventory_item_id' => '', 'quantity' => '4'],
        ]))->assertSessionHasNoErrors();

        $this->assertSame('28.00', $line->fresh()->subtotal);    // 4 × the original 7.00
        $this->assertSame('54.00', $order->fresh()->total_cost);
    }
}
