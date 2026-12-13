<?php

namespace Tests\Feature\Integration;

use App\Models\InventoryItem;
use App\Models\StorageLocation;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WasteExpiryRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesPurchaseOrders;
use Tests\TestCase;

// "View Details" pages for all four modules: read-only, with Back and Edit
class ViewDetailsTest extends TestCase
{
    use CreatesPurchaseOrders;
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => 'staff']);
    }

    // A details page has no editable fields or Save button in its content
    private function assertReadOnly(TestResponse $response): void
    {
        $main = str($response->getContent())->after('id="main-content"')->value();

        $this->assertDoesNotMatchRegularExpression('/<input(?![^>]*type="hidden")/', $main, 'No editable inputs');
        $this->assertStringNotContainsString('<textarea', $main);
        $this->assertStringNotContainsString('<select', $main);
        $this->assertStringNotContainsString('Save', $main);
    }

    public function test_inventory_item_details(): void
    {
        $item = InventoryItem::create([
            'item_name' => 'Chicken', 'category' => 'Food', 'unit' => 'kg',
            'quantity' => 3, 'minimum_stock' => 5, 'unit_price' => 13,
        ]);
        $supplier = Supplier::create(['name' => 'Fresh Farm']);
        $order = $this->orderWithItem(['supplier_id' => $supplier->id, 'inventory_item_id' => $item->id, 'item_name' => 'Chicken', 'quantity' => 2, 'unit' => 'kg', 'unit_price' => 13]);

        $this->actingAs($this->staff)->get(route('inventory.index'))
            ->assertSee(route('inventory.show', $item->id), false);

        $response = $this->get(route('inventory.show', $item->id))
            ->assertOk()
            ->assertSeeInOrder(['Item name', 'Chicken', 'Category', 'Food', 'Quantity in stock', '3 kg', 'Unit of measurement', 'kg',
                'Minimum stock level', '5 kg', 'Unit price', 'RM 13.00 / kg', 'Stock status', 'Low stock'])
            ->assertSee('Back to inventory')
            ->assertSee(route('inventory.edit', $item->id), false)
            ->assertSee($order->po_number);

        $this->assertReadOnly($response);
        $this->get(route('inventory.show', 999))->assertNotFound();
    }

    public function test_supplier_details_with_their_purchase_orders(): void
    {
        $supplier = Supplier::create([
            'name' => 'Fresh Farm', 'phone' => '012-345 6789', 'email' => 'orders@freshfarm.test',
            'address' => 'Lot 5, Kuantan', 'products_supplied' => 'Chicken, eggs',
        ]);
        $order = $this->orderWithItems(['supplier_id' => $supplier->id, 'status' => 'received'], [
            ['item_name' => 'Chicken', 'quantity' => 2, 'unit' => 'kg', 'unit_price' => 13],
            ['item_name' => 'Eggs', 'quantity' => 30, 'unit' => 'pieces', 'unit_price' => 0.45],
        ]);

        $this->actingAs($this->staff)->get(route('suppliers.index'))
            ->assertSee(route('suppliers.show', $supplier), false);

        $response = $this->get(route('suppliers.show', $supplier))
            ->assertOk()
            ->assertSeeInOrder(['Supplier name', 'Fresh Farm', 'Phone', '012-345 6789', 'Email', 'orders@freshfarm.test',
                'Address', 'Lot 5, Kuantan', 'Products supplied', 'Chicken, eggs'])
            ->assertSee('Back to suppliers')
            ->assertSee(route('suppliers.edit', $supplier), false)
            ->assertSee($order->po_number)
            ->assertSee('RM 39.50');    // spent: 26.00 + 13.50

        $this->assertReadOnly($response);
    }

    public function test_storage_location_details(): void
    {
        $location = StorageLocation::create([
            'name' => 'Walk-in Freezer', 'type' => 'Freezer', 'description' => 'Back of the kitchen',
            'is_active' => false, 'quantity' => 120,
        ]);

        $this->actingAs($this->staff)->get(route('storage-locations.index'))
            ->assertSee(route('storage-locations.show', $location), false);

        $response = $this->get(route('storage-locations.show', $location))
            ->assertOk()
            ->assertSeeInOrder(['Location name', 'Walk-in Freezer', 'Storage type', 'Freezer', 'Recorded quantity', '120 items',
                'Status', 'Inactive', 'Description', 'Back of the kitchen'])
            ->assertSee('Back to storage locations')
            ->assertSee(route('storage-locations.edit', $location), false);

        $this->assertReadOnly($response);
    }

    public function test_waste_record_details(): void
    {
        // Recorded by the signed-in staff member, who may therefore edit it
        $this->actingAs($this->staff);

        $record = WasteExpiryRecord::create([
            'item_name' => 'Fresh milk', 'quantity' => 2, 'unit' => 'litre', 'reason' => 'expired',
            'expiry_date' => '2026-10-10', 'record_date' => '2026-10-12', 'description' => 'Found at the back of the fridge',
        ]);

        $this->get(route('waste-expiry.index'))
            ->assertSee(route('waste-expiry.show', $record), false);

        $response = $this->get(route('waste-expiry.show', $record))
            ->assertOk()
            ->assertSeeInOrder(['Item name', 'Fresh milk', 'Quantity', '2.00 litre', 'Waste reason', 'Expired',
                'Expiry date', '10 Oct 2026', 'Record date', '12 Oct 2026', 'Found at the back of the fridge'])
            ->assertSee(route('waste-expiry.edit', $record), false);

        $this->assertReadOnly($response);
    }

    public function test_purchase_order_details_list_every_item(): void
    {
        $supplier = Supplier::create(['name' => 'Fresh Farm']);
        $order = $this->orderWithItems(['supplier_id' => $supplier->id, 'notes' => 'Back door'], [
            ['item_name' => 'Chicken', 'quantity' => 2, 'unit' => 'kg', 'unit_price' => 13],
            ['item_name' => 'Tomato', 'quantity' => 3, 'unit' => 'kg', 'unit_price' => 7],
        ]);

        $this->actingAs($this->staff)->get(route('purchases.index'))
            ->assertSee(route('purchases.show', $order), false);

        $this->get(route('purchases.show', $order))
            ->assertOk()
            ->assertSeeInOrder(['Purchase order number', $order->po_number, 'Purchase date', 'Supplier', 'Fresh Farm',
                'Ordered items', 'Chicken', '13.00', '26.00', 'Tomato', '7.00', '21.00', 'Grand total', 'RM 47.00'])
            ->assertSee('Back door')
            ->assertSee('Back to purchase orders')
            ->assertSee(route('purchases.edit', $order), false);
    }

    public function test_suppliers_cannot_open_internal_details_pages(): void
    {
        $supplierRecord = Supplier::create(['name' => 'Fresh Farm']);
        $supplier = User::factory()->create();
        $supplier->forceFill(['role' => 'supplier', 'supplier_id' => $supplierRecord->id])->save();

        $item = InventoryItem::create(['item_name' => 'Rice', 'category' => 'Food', 'unit' => 'kg', 'quantity' => 5, 'minimum_stock' => 1, 'unit_price' => 3]);
        $location = StorageLocation::create(['name' => 'Dry Store', 'type' => 'Dry Storage', 'is_active' => true]);

        foreach ([route('inventory.show', $item->id), route('suppliers.show', $supplierRecord), route('storage-locations.show', $location)] as $url) {
            $this->actingAs($supplier->fresh())->get($url)->assertRedirect(route('supplier.dashboard'));
        }
    }
}
