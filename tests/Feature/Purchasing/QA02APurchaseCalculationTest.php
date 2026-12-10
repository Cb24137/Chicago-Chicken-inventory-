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

/**
 * SQAD QA-02A: Accurate Purchase-Order Calculations. INTENDED BEHAVIOUR.
 *
 * Each test states what the scenario requires: subtotals and totals are
 * worked out on the server to the sen, and invalid quantities or totals are
 * refused with a validation error (never a server error).
 *
 * Tactics: Centralized Business Logic (PurchaseItem::calculateSubtotal and
 * sumAmounts) and Server-Side Input Validation (PurchaseController).
 *
 * Runs on the separate test database (chicago_chicken_inventory_test).
 */
class QA02APurchaseCalculationTest extends TestCase
{
    use CreatesPurchaseOrders;
    use ReadsOrderVersions;
    use RefreshDatabase;

    private const TOTAL_TOO_LARGE = 'The order total is too large. Please check the quantities.';

    // Quantity precision: at most two decimal places (QA-02A correction)
    private const TOO_PRECISE = 'Item %d: the quantity can have at most 2 decimal places (for example 2.35).';

    private User $staff;
    private Supplier $supplier;
    private InventoryItem $chicken;   // RM 13.00 / kg
    private InventoryItem $spice;     // RM  3.33 / kg
    private InventoryItem $rice;      // RM 10.00 / kg
    private InventoryItem $buns;      // RM  0.55 / pc
    private InventoryItem $wagyu;     // RM 100.00 / kg

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => 'staff']);
        $this->supplier = Supplier::create(['name' => 'Fresh Farm']);
        $this->supplierPortalAccount($this->supplier);

        $this->chicken = $this->item('Chicken', 'kg', 13.00);
        $this->spice = $this->item('Chili powder', 'kg', 3.33);
        $this->rice = $this->item('Rice', 'kg', 10.00);
        $this->buns = $this->item('Burger Buns', 'pcs', 0.55);
        $this->wagyu = $this->item('Wagyu', 'kg', 100.00);
    }

    private function item(string $name, string $unit, float $price): InventoryItem
    {
        return InventoryItem::create([
            'item_name' => $name, 'category' => 'Food', 'unit' => $unit,
            'quantity' => 10, 'minimum_stock' => 1, 'unit_price' => $price,
        ]);
    }

    // Submit the staff order form with these [item, quantity] rows
    private function submit(array $rows)
    {
        return $this->actingAs($this->staff)->post(route('purchases.store'), [
            'supplier_id' => $this->supplier->id,
            'items' => array_map(fn ($row) => ['inventory_item_id' => $row[0]->id, 'quantity' => $row[1]], $rows),
        ]);
    }

    private function savedOrder(): Purchase
    {
        return Purchase::with('items')->sole();
    }

    // ---------- 1. Fractional quantities ----------

    public function test_fractional_quantity_2_5_kg_at_rm_13_00_is_rm_32_50(): void
    {
        $this->submit([[$this->chicken, '2.5']])->assertSessionHasNoErrors();

        $order = $this->savedOrder();
        $line = $order->items->sole();

        $this->assertSame('2.50', $line->quantity);
        $this->assertSame('13.00', $line->unit_price);
        $this->assertSame('32.50', $line->subtotal);
        $this->assertSame('32.50', $order->total_cost);
    }

    // ---------- 2. Rounding to the sen ----------

    public function test_rounding_0_33_kg_at_rm_3_33_is_rm_1_10(): void
    {
        // 0.33 × 3.33 = 1.0989, rounded to the nearest sen = 1.10
        $this->submit([[$this->spice, '0.33']])->assertSessionHasNoErrors();

        $order = $this->savedOrder();
        $line = $order->items->sole();

        $this->assertSame('0.33', $line->quantity);
        $this->assertSame('3.33', $line->unit_price);
        $this->assertSame('1.10', $line->subtotal);
        $this->assertSame('1.10', $order->total_cost);
    }

    // ---------- 4. Invalid quantities are refused ----------

    public function test_zero_negative_nonnumeric_and_fractional_pieces_are_rejected(): void
    {
        $cases = [
            [$this->chicken, '0', 'Item 1: the quantity must be greater than zero.'],
            [$this->chicken, '-1', 'Item 1: the quantity must be greater than zero.'],
            [$this->chicken, 'abc', 'Item 1: the quantity must be a number.'],
            [$this->chicken, '', 'Item 1: enter a quantity.'],
            [$this->buns, '1.5', 'Item 1: “Burger Buns” is counted in pieces, so enter a whole number.'],
        ];

        foreach ($cases as [$item, $quantity, $message]) {
            $this->submit([[$item, $quantity]])
                ->assertStatus(302)
                ->assertSessionHasErrors(['items.0.quantity' => $message]);
        }

        $this->assertSame(0, Purchase::count());
        $this->assertSame(0, PurchaseItem::count());
    }

    // ---------- 5. Multi-item totals ----------

    public function test_the_order_total_is_the_sum_of_the_item_subtotals(): void
    {
        $this->submit([
            [$this->chicken, '2.5'],   // 2.50 × 13.00 = 32.50
            [$this->spice, '0.33'],    // 0.33 ×  3.33 =  1.10
            [$this->rice, '2'],        // 2.00 × 10.00 = 20.00
            [$this->buns, '3'],        // 3    ×  0.55 =  1.65
        ])->assertSessionHasNoErrors();

        $order = $this->savedOrder();

        $this->assertSame(['32.50', '1.10', '20.00', '1.65'], $order->items->pluck('subtotal')->all());
        $this->assertSame('55.25', $order->total_cost);

        // The saved total equals the saved subtotals added up in the database
        $this->assertSame('55.25', (string) PurchaseItem::where('purchase_id', $order->id)->sum('subtotal'));

        // Every saved line is consistent: quantity × unit price = subtotal
        foreach ($order->items as $line) {
            $this->assertSame(PurchaseItem::calculateSubtotal($line->quantity, $line->unit_price), $line->subtotal, $line->item_name);
        }
    }

    // ---------- 6. Large totals ----------

    public function test_totals_above_rm_99_999_999_99_are_rejected_with_a_validation_error(): void
    {
        // One line: 1,000,000 kg × RM 100.00 = RM 100,000,000.00
        $this->submit([[$this->wagyu, '1000000']])
            ->assertStatus(302)
            ->assertSessionHasErrors(['items' => self::TOTAL_TOO_LARGE]);

        // Two lines, each below the limit, together above it:
        // 600,000 × RM 100.00 = 60,000,000.00 and 900,000 × RM 50.00 = 45,000,000.00
        $saffron = $this->item('Saffron', 'kg', 50.00);

        $this->submit([[$this->wagyu, '600000'], [$saffron, '900000']])
            ->assertStatus(302)
            ->assertSessionHasErrors(['items' => self::TOTAL_TOO_LARGE]);

        $this->assertSame(0, Purchase::count());
        $this->assertSame(0, PurchaseItem::count());
    }

    // ---------- 3. Quantity precision (at most two decimal places) ----------

    public function test_quantities_with_more_than_two_decimal_places_are_rejected(): void
    {
        foreach (['2.345', '1.005', '0.004', '0.001', '1e3'] as $quantity) {
            $this->submit([[$this->rice, $quantity]])
                ->assertStatus(302)
                ->assertSessionHasErrors(['items.0.quantity' => sprintf(self::TOO_PRECISE, 1)]);
        }

        // Nothing is silently rounded and saved (no 2.35 kg or RM 0.00 orders)
        $this->assertSame(0, Purchase::count());
        $this->assertSame(0, PurchaseItem::count());
    }

    public function test_quantities_with_at_most_two_decimal_places_are_saved_exactly(): void
    {
        $oil = $this->item('Cooking Oil', 'litre', 6.80);

        // [item, quantity entered, quantity saved, subtotal]
        $cases = [
            [$this->chicken, '0.01', '0.01', '0.13'],              // 0.01 × 13.00 = 0.13
            [$this->rice, '2.35', '2.35', '23.50'],               // 2.35 × 10.00
            [$this->chicken, '2.5', '2.50', '32.50'],             // 2.50 × 13.00
            [$oil, '1.25', '1.25', '8.50'],                       // litres: 1.25 × 6.80
            [$this->wagyu, '999999.99', '999999.99', '99999999.00'],
        ];

        foreach ($cases as [$item, $entered, $saved, $subtotal]) {
            $this->submit([[$item, $entered]])->assertSessionHasNoErrors();

            $order = Purchase::with('items')->latest('id')->first();
            $line = $order->items->sole();

            $this->assertSame($saved, $line->quantity, "{$entered} {$item->item_name}");
            $this->assertSame($subtotal, $line->subtotal, "{$entered} {$item->item_name}");
            $this->assertSame($subtotal, $order->total_cost, "{$entered} {$item->item_name}");
        }

        // Litres follow the same rule
        $this->submit([[$oil, '1.255']])
            ->assertSessionHasErrors(['items.0.quantity' => sprintf(self::TOO_PRECISE, 1)]);

        $this->assertSame(count($cases), Purchase::count());
    }

    public function test_quantities_in_pieces_must_be_positive_whole_numbers(): void
    {
        $this->submit([[$this->buns, '3']])->assertSessionHasNoErrors();
        $this->assertSame('1.65', Purchase::latest('id')->first()->total_cost);   // 3 × 0.55

        $this->submit([[$this->buns, '1.5']])
            ->assertSessionHasErrors(['items.0.quantity' => 'Item 1: “Burger Buns” is counted in pieces, so enter a whole number.']);

        $this->submit([[$this->buns, '2.345']])
            ->assertSessionHasErrors(['items.0.quantity' => sprintf(self::TOO_PRECISE, 1)]);

        $this->submit([[$this->buns, '0']])
            ->assertSessionHasErrors(['items.0.quantity' => 'Item 1: the quantity must be greater than zero.']);

        $this->assertSame(1, Purchase::count());
    }

    public function test_editing_an_order_rejects_excessive_precision_and_keeps_the_order_unchanged(): void
    {
        $this->submit([[$this->chicken, '2.5']])->assertSessionHasNoErrors();
        $order = $this->savedOrder();
        $line = $order->items->sole();

        $edit = fn (string $quantity) => $this->actingAs($this->staff)->putFromEditForm($order, [
            'supplier_id' => $this->supplier->id,
            'items' => [['id' => $line->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => $quantity]],
        ]);

        foreach (['2.345', '0.004'] as $quantity) {
            $edit($quantity)->assertSessionHasErrors(['items.0.quantity' => sprintf(self::TOO_PRECISE, 1)]);
        }

        $order->refresh()->load('items');
        $this->assertSame('2.50', $order->items->sole()->quantity);
        $this->assertSame('32.50', $order->items->sole()->subtotal);
        $this->assertSame('32.50', $order->total_cost);
        $this->assertSame('pending', $order->approval_status);

        // A valid edit is still saved and recalculated
        $edit('2.35')->assertSessionHasNoErrors();

        $order->refresh()->load('items');
        $this->assertSame('2.35', $order->items->sole()->quantity);
        $this->assertSame('30.55', $order->items->sole()->subtotal);   // 2.35 × 13.00
        $this->assertSame('30.55', $order->total_cost);
    }

    public function test_each_invalid_row_is_identified_by_its_position(): void
    {
        $this->submit([
            [$this->chicken, '2.5'],     // item 1: valid
            [$this->spice, '0.333'],     // item 2: too precise
            [$this->rice, '2'],          // item 3: valid
            [$this->wagyu, '1.005'],     // item 4: too precise
        ])
            ->assertSessionHasErrors([
                'items.1.quantity' => sprintf(self::TOO_PRECISE, 2),
                'items.3.quantity' => sprintf(self::TOO_PRECISE, 4),
            ])
            ->assertSessionDoesntHaveErrors(['items.0.quantity', 'items.2.quantity']);

        $this->assertSame(0, Purchase::count());
    }

    public function test_a_total_just_below_the_limit_is_saved_exactly(): void
    {
        // 999,999.99 kg × RM 100.00 = RM 99,999,999.00
        $this->submit([[$this->wagyu, '999999.99']])->assertSessionHasNoErrors();

        $order = $this->savedOrder();
        $this->assertSame('999999.99', $order->items->sole()->quantity);
        $this->assertSame('99999999.00', $order->items->sole()->subtotal);
        $this->assertSame('99999999.00', $order->total_cost);
    }
}
