<?php

namespace Tests\Feature\Storage;

use App\Models\InventoryItem;
use App\Models\StorageAssignment;
use App\Models\StorageLocation;
use App\Models\StorageMovement;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\EditsInventoryItems;
use Tests\Concerns\WorksWithStorage;
use Tests\TestCase;

/**
 * SS10 – Inventory and storage consistency (Module 1 stock and Module 3
 * storage assignments).
 *
 * Rule under test, for every inventory item:
 *     assigned (sum of its storage assignments) + unassigned = total stock
 * in the item's own unit, with kg, litres and pieces never added together.
 */
class SS10InventoryStorageConsistencyTest extends TestCase
{
    use EditsInventoryItems;
    use RefreshDatabase;
    use WorksWithStorage;

    private User $staff;
    private StorageLocation $freezer;
    private StorageLocation $fridge;
    private StorageLocation $dryStore;
    private StorageLocation $closedStore;
    /** @var array<string, InventoryItem> */
    private array $items = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => 'staff']);

        $this->freezer = $this->location('Walk-in Freezer', ['capacity' => 50, 'capacity_unit' => 'kg']);
        $this->fridge = $this->location('Meat Refrigerator', ['type' => 'Refrigerator', 'capacity' => 40, 'capacity_unit' => 'kg']);
        $this->dryStore = $this->location('Dry Goods Store Room', ['type' => 'Dry Storage', 'capacity' => 100, 'capacity_unit' => 'kg']);
        $this->closedStore = $this->location('Old Pantry', ['type' => 'Dry Storage', 'is_active' => false]);

        foreach ([
            ['Chicken Breast', 'kg', 40], ['Chicken Wings', 'kg', 30], ['Flour', 'kg', 25],
            ['Burger Buns', 'pcs', 120], ['Cooking Oil', 'litre', 18],
        ] as [$name, $unit, $quantity]) {
            $this->items[$name] = $this->item(['item_name' => $name, 'unit' => $unit, 'quantity' => $quantity]);
        }

        // Assigned through the real Assign Inventory form
        $this->assign($this->items['Chicken Breast'], $this->freezer, '20')->assertSessionHas('success');
        $this->assign($this->items['Chicken Breast'], $this->fridge, '10')->assertSessionHas('success');
        $this->assign($this->items['Chicken Wings'], $this->freezer, '25')->assertSessionHas('success');
        $this->assign($this->items['Burger Buns'], $this->dryStore, '100')->assertSessionHas('success');
        $this->assign($this->items['Cooking Oil'], $this->dryStore, '18')->assertSessionHas('success');
        // Flour stays completely unassigned
    }

    /** Checks the rule for every item, straight from the database */
    private function assertEveryItemAddsUp(array $expected): void
    {
        foreach ($expected as $name => [$stock, $assigned, $unassigned]) {
            $item = InventoryItem::where('item_name', $name)->firstOrFail();
            $sum = (float) DB::table('storage_assignments')->where('inventory_item_id', $item->id)->sum('quantity');

            $this->assertEqualsWithDelta($stock, (float) $item->quantity, 0.001, "{$name}: total stock");
            $this->assertEqualsWithDelta($assigned, $sum, 0.001, "{$name}: sum of its storage assignments");
            $this->assertEqualsWithDelta($assigned, $item->assignedQuantity(), 0.001, "{$name}: assignedQuantity()");
            $this->assertEqualsWithDelta($unassigned, $item->unassignedQuantity(), 0.001, "{$name}: unassignedQuantity()");
            $this->assertEqualsWithDelta((float) $item->quantity, $item->assignedQuantity() + $item->unassignedQuantity(), 0.001, "{$name}: assigned + unassigned = stock");
        }
    }

    /** @return array<int, array<int, string>> rows of the n-th table on a page */
    private function tableRows(string $html, int $table): array
    {
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $xpath = new DOMXPath($dom);
        $rows = [];
        foreach ($xpath->query('(//table)[' . ($table + 1) . ']/tbody/tr') as $tr) {
            $rows[] = array_map(fn ($td) => trim(preg_replace('/\s+/', ' ', $td->textContent)), iterator_to_array($xpath->query('./td', $tr)));
        }

        return $rows;
    }

    public function test_assigned_plus_unassigned_equals_total_stock_for_every_item_in_its_own_unit(): void
    {
        $this->assertEveryItemAddsUp([
            'Chicken Breast' => [40, 30, 10],
            'Chicken Wings' => [30, 25, 5],
            'Flour' => [25, 0, 25],
            'Burger Buns' => [120, 100, 20],
            'Cooking Oil' => [18, 18, 0],
        ]);

        // The Inventory Assignments page shows the same figures, with units
        $unassigned = collect($this->tableRows($this->actingAs($this->staff)->get(route('storage.assignments.index'))->assertOk()->getContent(), 1))
            ->mapWithKeys(fn ($cells) => [$cells[0] => array_slice($cells, 2, 3)])
            ->all();

        $this->assertSame([
            'Burger Buns' => ['120 pcs', '100 pcs', '20 pcs'],
            'Chicken Breast' => ['40 kg', '30 kg', '10 kg'],
            'Chicken Wings' => ['30 kg', '25 kg', '5 kg'],
            'Flour' => ['25 kg', '0 kg', '25 kg'],
        ], $unassigned, 'Unassigned inventory table (Total stock | Assigned | Unassigned)');
        // Cooking Oil is fully assigned, so it is not listed as unassigned

        // Each item's details page (Module 1) shows the same three figures
        $this->actingAs($this->staff)->get(route('inventory.show', $this->items['Chicken Breast']->id))
            ->assertOk()
            ->assertSeeInOrder(['Total stock', '40 kg', 'Assigned to storage', '30 kg', 'Unassigned', '10 kg'])
            ->assertSee('Walk-in Freezer')->assertSee('Meat Refrigerator');
    }

    public function test_quantities_in_different_units_are_never_added_together(): void
    {
        $html = $this->actingAs($this->staff)->get(route('storage-locations.index', ['search' => 'Dry Goods']))->assertOk()->getContent();
        $row = $this->tableRows($html, 0)[0];

        // 100 pcs of buns and 18 litres of oil are shown separately, never as "118"
        $this->assertStringContainsString('100 pcs', $row[2]);
        $this->assertStringContainsString('18 litre', $row[2]);
        $this->assertStringNotContainsString('118', $row[2]);

        // Its capacity is in kg, so no percentage is calculated from pcs and litres
        $this->assertStringContainsString('mixed units', $row[3]);

        // Pieces must be whole numbers
        $this->assign($this->items['Burger Buns'], $this->fridge, '2.5')
            ->assertSessionHasErrors(['quantity' => 'Burger Buns is counted in pieces, so enter a whole number.']);
    }

    public function test_a_transfer_moves_stock_between_locations_without_changing_any_total(): void
    {
        $this->transfer($this->items['Chicken Breast'], $this->freezer, $this->fridge, '4')
            ->assertSessionHas('success');

        $this->assertSame('16.00', $this->stored($this->items['Chicken Breast'], $this->freezer));
        $this->assertSame('14.00', $this->stored($this->items['Chicken Breast'], $this->fridge));
        $this->assertEveryItemAddsUp(['Chicken Breast' => [40, 30, 10]]);

        $movement = StorageMovement::where('type', 'transferred')->sole();
        $this->assertSame(['Walk-in Freezer', 'Meat Refrigerator', '4.00'], [$movement->from_location_name, $movement->to_location_name, $movement->quantity]);

        $this->actingAs($this->staff)->get(route('storage.transfers.index'))->assertOk()
            ->assertSeeInOrder(['Chicken Breast', '4 kg', 'Walk-in Freezer', 'Meat Refrigerator']);
    }

    public function test_corrections_and_removals_keep_assigned_plus_unassigned_equal_to_stock(): void
    {
        $wings = StorageAssignment::where('inventory_item_id', $this->items['Chicken Wings']->id)->sole();
        $this->correct($wings, '22')->assertSessionHas('success');
        $this->assertEveryItemAddsUp(['Chicken Wings' => [30, 22, 8]]);

        $breastInFridge = StorageAssignment::where('inventory_item_id', $this->items['Chicken Breast']->id)
            ->where('storage_location_id', $this->fridge->id)->sole();
        $this->actingAs($this->staff)->delete(route('storage.assignments.destroy', $breastInFridge))->assertSessionHas('success');
        $this->assertEveryItemAddsUp(['Chicken Breast' => [40, 20, 20]]);

        // Removing from storage never deletes or reduces the Module 1 stock
        $this->assertSame('40.00', $this->items['Chicken Breast']->fresh()->quantity);
    }

    public function test_invalid_assignments_and_transfers_are_refused_and_change_nothing(): void
    {
        $before = $this->storageSnapshot();
        $breast = $this->items['Chicken Breast'];
        $flour = $this->items['Flour'];

        $cases = [
            'more than the unassigned stock' => [fn () => $this->assign($flour, $this->dryStore, '26'), 'quantity', 'Only 25 kg of Flour is unassigned'],
            'zero' => [fn () => $this->assign($flour, $this->dryStore, '0'), 'quantity', 'Enter a quantity greater than zero.'],
            'negative' => [fn () => $this->assign($flour, $this->dryStore, '-5'), 'quantity', 'Enter a quantity greater than zero.'],
            'more than 2 decimals' => [fn () => $this->assign($flour, $this->dryStore, '1.555'), 'quantity', 'at most 2 decimal places'],
            'not a number' => [fn () => $this->assign($flour, $this->dryStore, 'ten'), 'quantity', 'must be a number'],
            'inactive location' => [fn () => $this->assign($flour, $this->closedStore, '5'), 'storage_location_id', 'Inactive locations cannot receive new stock.'],
            'unknown item' => [fn () => $this->actingAs($this->staff)->post(route('storage.assignments.store'), ['inventory_item_id' => 999999, 'storage_location_id' => $this->dryStore->id, 'quantity' => '1', 'request_token' => (string) Str::uuid()]), 'inventory_item_id', 'Choose an item from the inventory list.'],
            'duplicate assignment' => [fn () => $this->assign($breast, $this->freezer, '5'), 'storage_location_id', 'Walk-in Freezer already holds 20 kg of Chicken Breast'],
            'transfer more than held' => [fn () => $this->transfer($breast, $this->fridge, $this->freezer, '11'), 'quantity', 'Only 10 kg of Chicken Breast is stored in Meat Refrigerator'],
            'transfer to the same location' => [fn () => $this->transfer($breast, $this->freezer, $this->freezer, '1'), 'to_location_id', 'Stock cannot be transferred to the location it is already in.'],
            'transfer to an inactive location' => [fn () => $this->transfer($breast, $this->freezer, $this->closedStore, '1'), 'to_location_id', 'Stock cannot be transferred to an inactive location.'],
            'transfer from a location without it' => [fn () => $this->transfer($flour, $this->freezer, $this->fridge, '1'), 'from_location_id', 'Flour is not stored in Walk-in Freezer.'],
            'correction above the stock' => [fn () => $this->correct(StorageAssignment::where('inventory_item_id', $breast->id)->where('storage_location_id', $this->freezer->id)->sole(), '31'), 'quantity', 'At most 30 kg can be recorded here'],
            'negative correction' => [fn () => $this->correct(StorageAssignment::where('inventory_item_id', $breast->id)->where('storage_location_id', $this->freezer->id)->sole(), '-1'), 'quantity', 'cannot be negative'],
        ];

        foreach ($cases as $case => [$send, $field, $message]) {
            $response = $send();
            $response->assertSessionHasErrors($field);
            $this->assertStringContainsString($message, session('errors')->first($field), "Case: {$case}");
            $this->assertSame($before, $this->storageSnapshot(), "Case \"{$case}\" changed data.");
        }
    }

    public function test_module_1_cannot_reduce_stock_change_the_unit_or_delete_an_item_below_what_storage_holds(): void
    {
        $breast = $this->items['Chicken Breast'];   // 30 kg assigned
        $before = $this->storageSnapshot();

        $this->actingAs($this->staff)->put(route('inventory.update', $breast->id), $this->inventoryEditForm($breast, ['quantity' => '25']))
            ->assertSessionHasErrors(['quantity']);
        $this->assertStringContainsString('30 kg of this item is assigned to storage locations', session('errors')->first('quantity'));

        $this->actingAs($this->staff)->put(route('inventory.update', $breast->id), $this->inventoryEditForm($breast, ['unit' => 'pcs']))
            ->assertSessionHasErrors(['unit']);

        $this->actingAs($this->staff)->delete(route('inventory.destroy', $breast->id))->assertSessionHas('error');
        $this->assertNotNull($breast->fresh(), 'An item with stock in storage must not be deleted.');

        $this->assertSame($before, $this->storageSnapshot());
        $this->assertEveryItemAddsUp(['Chicken Breast' => [40, 30, 10]]);
    }

    public function test_monitoring_reports_storage_that_no_longer_matches_module_1_stock_until_it_is_corrected(): void
    {
        $this->actingAs($this->staff)->get(route('storage.monitoring.index'))->assertOk()->assertDontSee('Over-assigned')->assertDontSee('is assigned to storage but only');
        $this->assertSame(0, Artisan::call('storage:check-consistency'));

        // Simulates a change made outside the application (for example an
        // old Module 1 backup restored): stock now lower than what storage holds
        DB::table('inventory_items')->where('id', $this->items['Chicken Wings']->id)->update(['quantity' => 20]);

        $this->actingAs($this->staff)->get(route('storage.monitoring.index'))->assertOk()
            ->assertSeeInOrder(['Chicken Wings: 25 kg is assigned to storage but only', '20 kg is in stock. Correct the storage quantities.'])
            ->assertSee('Over-assigned');
        $this->assertSame(1, Artisan::call('storage:check-consistency'));

        // Staff correct the storage quantity through the normal form
        $this->correct(StorageAssignment::where('inventory_item_id', $this->items['Chicken Wings']->id)->sole(), '20')->assertSessionHas('success');

        $this->actingAs($this->staff)->get(route('storage.monitoring.index'))->assertOk()->assertDontSee('Over-assigned')->assertDontSee('is assigned to storage but only');
        $this->assertSame(0, Artisan::call('storage:check-consistency'));
        $this->assertEveryItemAddsUp(['Chicken Wings' => [20, 20, 0]]);
    }
}
