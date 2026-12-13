<?php

namespace Tests\Feature\Storage;

use App\Models\ActivityLog;
use App\Models\InventoryItem;
use App\Models\StorageAssignment;
use App\Models\StorageLocation;
use App\Models\StorageMovement;
use App\Models\StorageTemperatureReading;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesPurchaseOrders;
use Tests\Concerns\EditsInventoryItems;
use Tests\TestCase;

// Module 3: Food Storage & Inventory Location Management
class StorageManagementTest extends TestCase
{
    use CreatesPurchaseOrders;
    use EditsInventoryItems;
    use RefreshDatabase;

    private User $staff;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => 'staff', 'name' => 'Sam Staff']);
        $this->admin = User::factory()->create(['role' => 'admin', 'name' => 'Ada Admin']);
    }

    // ---------- Helpers ----------

    private function item(array $attributes = []): InventoryItem
    {
        return InventoryItem::create($attributes + [
            'item_name' => 'Frozen Chicken', 'category' => 'Food', 'unit' => 'kg',
            'quantity' => 30, 'minimum_stock' => 5, 'unit_price' => 12,
        ]);
    }

    private function location(string $name, array $attributes = []): StorageLocation
    {
        return StorageLocation::create($attributes + ['name' => $name, 'type' => 'Freezer', 'is_active' => true]);
    }

    private function assign(InventoryItem $item, StorageLocation $location, mixed $quantity, array $extra = []): TestResponse
    {
        return $this->actingAs($this->staff)->post(route('storage.assignments.store'), $extra + [
            'inventory_item_id' => $item->id,
            'storage_location_id' => $location->id,
            'quantity' => $quantity,
            'request_token' => (string) Str::uuid(),
        ]);
    }

    private function transfer(InventoryItem $item, StorageLocation $from, StorageLocation $to, mixed $quantity, array $extra = []): TestResponse
    {
        return $this->actingAs($this->staff)->post(route('storage.transfers.store'), $extra + [
            'inventory_item_id' => $item->id,
            'from_location_id' => $from->id,
            'to_location_id' => $to->id,
            'quantity' => $quantity,
            'request_token' => (string) Str::uuid(),
        ]);
    }

    private function correct(StorageAssignment $assignment, mixed $quantity, ?string $reason = 'Physical count'): TestResponse
    {
        return $this->actingAs($this->staff)->put(route('storage.assignments.update', $assignment), [
            'quantity' => $quantity,
            'reason' => $reason,
            'request_token' => (string) Str::uuid(),
        ]);
    }

    // Quantity stored for an item in a location, e.g. "20.00" (null when none)
    private function stored(InventoryItem $item, StorageLocation $location): ?string
    {
        return StorageAssignment::where('inventory_item_id', $item->id)
            ->where('storage_location_id', $location->id)
            ->value('quantity');
    }

    private function assertErrorContains(TestResponse $response, string $field, string $text): void
    {
        $response->assertSessionHasErrors($field);
        $this->assertStringContainsString($text, session('errors')->first($field));
    }

    // ---------- 1. Storage location CRUD ----------

    public function test_storage_locations_can_be_created_viewed_updated_and_deleted_with_capacity_and_limits(): void
    {
        $this->actingAs($this->staff)->post(route('storage-locations.store'), [
            'name' => 'Freezer A', 'type' => 'Freezer', 'is_active' => '1', 'description' => 'Back kitchen',
            'capacity' => '100', 'capacity_unit' => 'kg', 'min_temperature' => '-25', 'max_temperature' => '-18',
        ])->assertRedirect(route('storage-locations.index'))->assertSessionHas('success');

        $location = StorageLocation::firstWhere('name', 'Freezer A');
        $this->assertSame(['100.00', 'kg', '-25.0', '-18.0'], [$location->capacity, $location->capacity_unit, $location->min_temperature, $location->max_temperature]);

        $this->actingAs($this->staff)->get(route('storage-locations.show', $location))
            ->assertOk()
            ->assertSeeInOrder(['Location name', 'Freezer A', 'Storage type', 'Freezer', 'Status', 'Active', 'Description', 'Back kitchen', 'Capacity', '100 kg', 'Temperature limits', '-25 °C to -18 °C'])
            ->assertSee('Back to storage locations')
            ->assertSee(route('storage.assignments.create', ['storage_location_id' => $location->id]), false);

        $this->actingAs($this->staff)->get(route('storage-locations.edit', $location))->assertOk()->assertSee('name="capacity"', false);

        $this->actingAs($this->staff)->put(route('storage-locations.update', $location), [
            'name' => 'Freezer A', 'type' => 'Freezer', 'is_active' => '0', 'capacity' => '120', 'capacity_unit' => 'kg',
            'min_temperature' => '', 'max_temperature' => '',   // cleared on the form
            'version' => $location->fresh()->version(),          // sent by the edit form
        ])->assertRedirect(route('storage-locations.index'));

        $location->refresh();
        $this->assertFalse($location->is_active);
        $this->assertSame('120.00', $location->capacity);
        $this->assertNull($location->max_temperature);
        $this->assertDatabaseHas('activity_logs', ['module' => 'storage', 'action' => 'deactivated', 'user_id' => $this->staff->id]);

        $this->actingAs($this->staff)->delete(route('storage-locations.destroy', $location))
            ->assertRedirect(route('storage-locations.index'));
        $this->assertModelMissing($location);
    }

    public function test_storage_location_input_is_validated(): void
    {
        $base = ['name' => 'Dry Shelf', 'type' => 'Dry Storage', 'is_active' => '1'];
        $store = fn (array $data) => $this->actingAs($this->staff)->post(route('storage-locations.store'), $data + $base);

        $store(['capacity' => '50'])->assertSessionHasErrors('capacity_unit');
        $store(['capacity_unit' => 'kg'])->assertSessionHasErrors('capacity');
        $store(['capacity' => '-5', 'capacity_unit' => 'kg'])->assertSessionHasErrors('capacity');
        $store(['capacity' => '10', 'capacity_unit' => 'boxes'])->assertSessionHasErrors('capacity_unit');
        $store(['type' => 'Garage'])->assertSessionHasErrors('type');
        $store(['quantity' => '2.5'])->assertSessionHasErrors('quantity');
        $this->assertErrorContains($store(['name' => '76786']), 'name', 'cannot contain numbers');
        $store(['name' => 'Freezer 1'])->assertSessionHasErrors('name');

        // Limits only for temperature-monitored types, in a sensible range, max >= min
        $this->assertErrorContains($store(['min_temperature' => '2']), 'min_temperature', 'only used for Freezer and Refrigerator');
        $store(['type' => 'Refrigerator', 'min_temperature' => '5', 'max_temperature' => '1'])->assertSessionHasErrors('max_temperature');
        $store(['type' => 'Refrigerator', 'max_temperature' => '100'])->assertSessionHasErrors('max_temperature');

        $this->assertSame(0, StorageLocation::count());

        // A maximum alone is fine (e.g. "-18 °C or colder")
        $store(['type' => 'Freezer', 'max_temperature' => '-18'])->assertSessionHasNoErrors();
        $this->assertSame('-18 °C or colder', StorageLocation::first()->temperatureLimitsLabel());

        $store(['name' => 'Dry Shelf'])->assertSessionHasErrors('name');
    }

    // ---------- 2-4. Assignments ----------

    public function test_inventory_can_be_assigned_to_an_active_storage_location(): void
    {
        $chicken = $this->item();
        $freezer = $this->location('Freezer A');

        $this->actingAs($this->staff)->get(route('storage.assignments.create', ['inventory_item_id' => $chicken->id]))
            ->assertOk()
            ->assertSee('Frozen Chicken — 30 kg unassigned of 30 kg')
            ->assertSee('Recorded automatically');

        $this->assign($chicken, $freezer, '20', ['notes' => 'Top shelf'])
            ->assertRedirect(route('storage-locations.show', $freezer))
            ->assertSessionHas('success', 'Assigned 20 kg of Frozen Chicken to Freezer A. 10 kg of Frozen Chicken is still unassigned.');

        $this->assertSame('20.00', $this->stored($chicken, $freezer));
        $this->assertSame('30.00', $chicken->fresh()->quantity, 'Assigning never changes Module 1 stock');

        $this->assertDatabaseHas('storage_movements', [
            'type' => 'assigned', 'inventory_item_id' => $chicken->id, 'to_location_id' => $freezer->id,
            'quantity' => '20.00', 'quantity_before' => '0.00', 'quantity_after' => '20.00', 'user_id' => $this->staff->id,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'module' => 'storage', 'action' => 'assigned', 'user_id' => $this->staff->id,
            'description' => 'Assigned 20 kg of Frozen Chicken to Freezer A – Top shelf',
        ]);

        $this->actingAs($this->staff)->get(route('storage-locations.show', $freezer))
            ->assertOk()
            ->assertSeeInOrder(['Assigned inventory', 'Frozen Chicken', 'Top shelf', 'Food', '20', 'kg']);
    }

    public function test_one_item_can_be_split_across_locations_but_never_over_allocated(): void
    {
        $chicken = $this->item();
        [$a, $b, $c] = [$this->location('Freezer A'), $this->location('Freezer B'), $this->location('Freezer C')];

        $this->assign($chicken, $a, '20')->assertSessionHasNoErrors();
        $this->assertErrorContains($this->assign($chicken, $b, '15'), 'quantity',
            'Only 10 kg of Frozen Chicken is unassigned (stock 30 kg, already assigned 20 kg). Enter 10 kg or less.');

        $this->assign($chicken, $b, '10')->assertSessionHas('success', 'Assigned 10 kg of Frozen Chicken to Freezer B. All Frozen Chicken stock is now assigned to storage locations.');
        $this->assertErrorContains($this->assign($chicken, $c, '0.01'), 'quantity', 'All 30 kg of Frozen Chicken is already assigned');

        $this->assertSame(['20.00', '10.00', null], [$this->stored($chicken, $a), $this->stored($chicken, $b), $this->stored($chicken, $c)]);
        $this->assertSame(30.0, $chicken->fresh()->assignedQuantity());
        $this->assertSame(0.0, $chicken->fresh()->unassignedQuantity());

        // Module 1 item page shows where the stock is
        $this->actingAs($this->staff)->get(route('inventory.show', $chicken->id))
            ->assertOk()
            ->assertSeeInOrder(['Storage locations', 'Total stock', '30 kg', 'Assigned to storage', '30 kg', 'Unassigned', '0 kg', 'Freezer A', '20 kg', 'Freezer B', '10 kg']);
    }

    public function test_assignments_reject_invalid_quantities_and_inactive_locations(): void
    {
        $chicken = $this->item();
        $patties = $this->item(['item_name' => 'Chicken Patties', 'unit' => 'pcs', 'quantity' => 50]);
        $freezer = $this->location('Freezer A');
        $old = $this->location('Old Freezer', ['is_active' => false]);

        foreach (['-5', '0', 'lots', '1.234', ''] as $invalid) {
            $this->assign($chicken, $freezer, $invalid)->assertSessionHasErrors('quantity');
        }

        $this->assertErrorContains($this->assign($patties, $freezer, '2.5'), 'quantity', 'counted in pieces, so enter a whole number');
        $this->assertErrorContains($this->assign($chicken, $old, '5'), 'storage_location_id', 'Choose an active storage location');
        $this->assign($chicken, $freezer, '5', ['request_token' => ''])->assertSessionHasErrors('request_token');
        $this->assign($chicken, $freezer, '5', ['inventory_item_id' => 999])->assertSessionHasErrors('inventory_item_id');

        $this->assertSame(0, StorageAssignment::count());
        $this->assertSame(0, StorageMovement::count());

        // Only active locations are offered on the form
        $this->actingAs($this->staff)->get(route('storage.assignments.create'))
            ->assertSee('Freezer A (Freezer)')
            ->assertDontSee('Old Freezer');
    }

    public function test_assigning_to_the_same_location_again_must_be_consolidated_on_purpose(): void
    {
        $chicken = $this->item();
        $freezer = $this->location('Freezer A');

        $this->assign($chicken, $freezer, '10');
        $this->assertErrorContains($this->assign($chicken, $freezer, '5'), 'storage_location_id', 'Freezer A already holds 10 kg of Frozen Chicken');
        $this->assertSame('10.00', $this->stored($chicken, $freezer));

        $this->assign($chicken, $freezer, '5', ['add_to_existing' => '1'])->assertSessionHasNoErrors();

        $this->assertSame('15.00', $this->stored($chicken, $freezer));
        $this->assertSame(1, StorageAssignment::count(), 'Still one row for the item and location');
        $this->assertSame(['0.00', '10.00'], StorageMovement::orderBy('id')->pluck('quantity_before')->all());
    }

    // ---------- 5-9. Transfers ----------

    public function test_inventory_can_be_transferred_between_locations_without_changing_total_stock(): void
    {
        $chicken = $this->item();
        [$a, $b] = [$this->location('Freezer A'), $this->location('Freezer B')];
        $this->assign($chicken, $a, '20');

        $this->actingAs($this->staff)->get(route('storage.transfers.create', ['inventory_item_id' => $chicken->id, 'from_location_id' => $a->id]))
            ->assertOk()
            ->assertSee('Transfer date');

        $this->transfer($chicken, $a, $b, '5', ['reason' => 'Defrosting Freezer A'])
            ->assertRedirect(route('storage-locations.show', $a))
            ->assertSessionHas('success', 'Transferred 5 kg of Frozen Chicken from Freezer A to Freezer B. Total stock of Frozen Chicken is unchanged at 30 kg.');

        $this->assertSame(['15.00', '5.00'], [$this->stored($chicken, $a), $this->stored($chicken, $b)]);
        $this->assertSame('30.00', $chicken->fresh()->quantity);
        $this->assertSame(20.0, $chicken->fresh()->assignedQuantity(), 'A transfer moves stock; it never creates or removes any');

        $this->assertDatabaseHas('storage_movements', [
            'type' => 'transferred', 'from_location_id' => $a->id, 'to_location_id' => $b->id,
            'quantity' => '5.00', 'reason' => 'Defrosting Freezer A', 'user_id' => $this->staff->id,
        ]);

        // Moving the rest empties the source location
        $this->transfer($chicken, $a, $b, '15')->assertSessionHasNoErrors();
        $this->assertNull($this->stored($chicken, $a));
        $this->assertSame('20.00', $this->stored($chicken, $b));

        $this->actingAs($this->staff)->get(route('storage.transfers.index'))
            ->assertOk()
            ->assertSeeInOrder(['Frozen Chicken', '15 kg', 'Freezer A', 'Freezer B', 'Frozen Chicken', '5 kg', 'Freezer A', 'Freezer B', 'Defrosting Freezer A', 'Sam Staff']);
        $this->actingAs($this->staff)->get(route('storage.transfers.index', ['location' => $b->id, 'search' => 'nothing']))
            ->assertSee('No transfers match your filters');
    }

    public function test_invalid_transfers_are_rejected_and_change_nothing(): void
    {
        $chicken = $this->item();
        [$a, $b] = [$this->location('Freezer A'), $this->location('Freezer B')];
        $inactive = $this->location('Old Freezer', ['is_active' => false]);
        $empty = $this->location('Dry Shelf', ['type' => 'Dry Storage']);
        $this->assign($chicken, $a, '20');

        $this->assertErrorContains($this->transfer($chicken, $a, $b, '25'), 'quantity', 'Only 20 kg of Frozen Chicken is stored in Freezer A');
        $this->assertErrorContains($this->transfer($chicken, $a, $inactive, '5'), 'to_location_id', 'Stock cannot be transferred to an inactive location');
        $this->assertErrorContains($this->transfer($chicken, $a, $a, '5'), 'to_location_id', 'Choose a different destination');
        $this->assertErrorContains($this->transfer($chicken, $empty, $b, '5'), 'from_location_id', 'Frozen Chicken is not stored in Dry Shelf');
        $this->transfer($chicken, $a, $b, '-1')->assertSessionHasErrors('quantity');
        $this->transfer($chicken, $a, $b, '0')->assertSessionHasErrors('quantity');

        $this->assertSame(['20.00', null], [$this->stored($chicken, $a), $this->stored($chicken, $b)]);
        $this->assertSame(0, StorageMovement::where('type', 'transferred')->count());
    }

    public function test_inactive_locations_can_still_be_emptied_by_transfer(): void
    {
        $chicken = $this->item();
        [$a, $b] = [$this->location('Freezer A'), $this->location('Freezer B')];
        $this->assign($chicken, $a, '20');
        $a->update(['is_active' => false]);

        $this->transfer($chicken, $a, $b, '20')->assertSessionHasNoErrors();
        $this->assertSame('20.00', $this->stored($chicken, $b));
    }

    public function test_repeated_submissions_of_the_same_form_are_processed_once(): void
    {
        $chicken = $this->item();
        [$a, $b] = [$this->location('Freezer A'), $this->location('Freezer B')];

        $assignToken = (string) Str::uuid();
        $this->assign($chicken, $a, '20', ['request_token' => $assignToken])->assertSessionHasNoErrors();
        $this->assign($chicken, $a, '20', ['request_token' => $assignToken])
            ->assertSessionHas('success', 'This form was already submitted, so nothing was changed again.');

        $transferToken = (string) Str::uuid();
        $this->transfer($chicken, $a, $b, '5', ['request_token' => $transferToken]);
        $this->transfer($chicken, $a, $b, '5', ['request_token' => $transferToken])
            ->assertSessionHas('success', 'This transfer was already submitted, so nothing was changed again.');

        $this->assertSame(['15.00', '5.00'], [$this->stored($chicken, $a), $this->stored($chicken, $b)]);
        $this->assertSame(1, StorageMovement::where('type', 'assigned')->count());
        $this->assertSame(1, StorageMovement::where('type', 'transferred')->count());
    }

    public function test_stored_quantities_can_be_corrected_within_the_available_stock(): void
    {
        $chicken = $this->item();
        [$a, $b] = [$this->location('Freezer A'), $this->location('Freezer B')];
        $this->assign($chicken, $a, '20');
        $this->assign($chicken, $b, '5');
        $atA = StorageAssignment::where('storage_location_id', $a->id)->first();

        $this->actingAs($this->staff)->get(route('storage.assignments.edit', $atA))
            ->assertOk()
            ->assertSee('At most 25 kg can be recorded here.');

        $this->correct($atA, '18')->assertSessionHasNoErrors();
        $this->assertSame('18.00', $this->stored($chicken, $a));
        $this->assertDatabaseHas('storage_movements', [
            'type' => 'corrected', 'from_location_id' => $a->id, 'quantity' => '2.00',
            'quantity_before' => '20.00', 'quantity_after' => '18.00', 'reason' => 'Physical count',
        ]);

        $this->assertErrorContains($this->correct($atA, '26'), 'quantity', 'At most 25 kg can be recorded here');
        $this->correct($atA, '-1')->assertSessionHasErrors('quantity');
        $this->correct($atA, '19', null)->assertSessionHasErrors('reason');
        $this->assertErrorContains($this->correct($atA, '18'), 'quantity', 'already the recorded quantity');

        $this->correct($atA, '25')->assertSessionHasNoErrors();
        $this->assertSame('30.00', $chicken->fresh()->quantity, 'Corrections never change Module 1 stock');

        // 0 removes the item from the location
        $this->correct($atA, '0')->assertSessionHasNoErrors();
        $this->assertNull($this->stored($chicken, $a));
        $this->assertDatabaseHas('storage_movements', ['type' => 'removed', 'from_location_id' => $a->id, 'quantity' => '25.00']);

        // An inactive location's quantity can only go down
        $b->update(['is_active' => false]);
        $atB = StorageAssignment::where('storage_location_id', $b->id)->first();
        $this->assertErrorContains($this->correct($atB, '6'), 'quantity', 'is inactive, so its quantity can only be lowered');
        $this->correct($atB, '4')->assertSessionHasNoErrors();
    }

    public function test_an_assignment_can_be_removed_without_deleting_or_wasting_the_item(): void
    {
        $chicken = $this->item();
        [$a, $b] = [$this->location('Freezer A'), $this->location('Freezer B')];
        $this->assign($chicken, $a, '20');
        $this->assign($chicken, $b, '10');
        $atA = StorageAssignment::where('storage_location_id', $a->id)->first();

        $this->actingAs($this->staff)->from(route('storage-locations.show', $a))
            ->delete(route('storage.assignments.destroy', $atA))
            ->assertRedirect(route('storage-locations.show', $a))
            ->assertSessionHas('success', 'Removed Frozen Chicken (20 kg) from Freezer A. The inventory item was not deleted or recorded as waste: 20 kg of Frozen Chicken is now unassigned stock.');

        $this->assertModelMissing($atA);
        $this->assertModelExists($chicken);
        $this->assertSame('30.00', $chicken->fresh()->quantity, 'Removing never changes Module 1 stock');
        $this->assertSame('10.00', $this->stored($chicken, $b), 'Other locations are untouched');
        $this->assertSame(20.0, $chicken->fresh()->unassignedQuantity());
        $this->assertSame(0, \App\Models\WasteExpiryRecord::count(), 'Nothing is recorded as waste');
        $this->assertDatabaseHas('storage_movements', [
            'type' => 'removed', 'from_location_id' => $a->id, 'quantity' => '20.00', 'quantity_after' => '0.00', 'user_id' => $this->staff->id,
        ]);
        $this->assertDatabaseHas('activity_logs', ['module' => 'storage', 'action' => 'removed', 'description' => 'Removed 20 kg of Frozen Chicken from Freezer A']);

        // A second click finds nothing left to remove
        $this->actingAs($this->staff)->from(route('storage-locations.show', $a))
            ->delete(route('storage.assignments.destroy', $atA))
            ->assertRedirect(route('storage-locations.show', $a))
            ->assertSessionHas('success', 'This item was already removed from the location. Nothing else was changed.');
        $this->assertSame(1, StorageMovement::where('type', 'removed')->count());
    }

    public function test_location_details_list_each_product_with_its_date_assigned_and_actions(): void
    {
        $chicken = $this->item();
        $patties = $this->item(['item_name' => 'Burger Patties', 'unit' => 'pcs', 'quantity' => 50]);
        $freezer = $this->location('Freezer A');

        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-10-01 09:00:00'));
        $this->assign($chicken, $freezer, '20');
        $this->assign($patties, $freezer, '50');
        $this->travelBack();

        $assignment = StorageAssignment::where('inventory_item_id', $chicken->id)->first();

        $this->actingAs($this->staff)->get(route('storage-locations.show', $freezer))
            ->assertOk()
            ->assertSee('2 products')
            ->assertSeeInOrder(['Item Name', 'Category', 'Quantity', 'Unit', 'Date Assigned', 'Actions'])
            ->assertSeeInOrder(['Burger Patties', 'Food', '50', 'pcs', '01 Oct 2026', 'Frozen Chicken', 'Food', '20', 'kg', '01 Oct 2026'])
            ->assertSeeInOrder(['Total stored', '20 kg', '50 pcs'])
            // View Inventory Item, Edit Assigned Quantity, Transfer Item, Remove Assignment
            ->assertSee(route('inventory.show', $chicken->id), false)
            ->assertSee(route('storage.assignments.edit', $assignment), false)
            ->assertSee(e(route('storage.transfers.create', ['inventory_item_id' => $chicken->id, 'from_location_id' => $freezer->id])), false)
            ->assertSee('action="' . route('storage.assignments.destroy', $assignment) . '"', false)
            ->assertSee('The item stays in inventory; its stock just becomes unassigned.');
    }

    public function test_overview_shows_the_products_in_each_location_without_mixing_units(): void
    {
        $chicken = $this->item();
        $wings = $this->item(['item_name' => 'Chicken Wings', 'quantity' => 15]);
        $patties = $this->item(['item_name' => 'Burger Patties', 'unit' => 'pcs', 'quantity' => 50]);
        $freezer = $this->location('Freezer A', ['quantity' => 84]);
        $this->location('Dry Storage A', ['type' => 'Dry Storage', 'quantity' => 72]);
        $this->location('Empty Shelf', ['type' => 'Dry Storage']);

        $this->assign($chicken, $freezer, '20');
        $this->assign($wings, $freezer, '15');
        $this->assign($patties, $freezer, '50');

        $this->actingAs($this->staff)->get(route('storage-locations.index', ['search' => 'Freezer A']))
            ->assertSee('Assigned Items')
            ->assertSeeInOrder(['3 products', '35 kg', '50 pcs']);

        // The old figure is shown as legacy, never as stock
        $this->actingAs($this->staff)->get(route('storage-locations.index', ['search' => 'Dry Storage A']))
            ->assertSeeInOrder(['Dry Storage A', 'No products assigned', 'Legacy count: 72 (not linked to stock)'])
            ->assertDontSee('72 items');

        $names = fn (array $query) => $this->actingAs($this->staff)->get(route('storage-locations.index', $query))
            ->viewData('locations')->pluck('name')->sort()->values()->all();
        $this->assertSame(['Dry Storage A'], $names(['stock' => 'legacy']), 'Only locations still waiting for their real products');
    }

    public function test_a_legacy_count_can_only_be_cleared_after_real_products_are_assigned(): void
    {
        $chicken = $this->item();
        $shelf = $this->location('Dry Storage A', ['type' => 'Dry Storage', 'quantity' => 72]);
        $clear = fn () => $this->actingAs($this->staff)->from(route('storage-locations.show', $shelf))
            ->patch(route('storage-locations.legacy.clear', $shelf));

        $this->actingAs($this->staff)->get(route('storage-locations.show', $shelf))
            ->assertSee('Legacy count only.')
            ->assertDontSee('Clear Legacy Count');

        $clear()->assertSessionHas('error', fn ($message) => str_contains($message, 'Assign the real products kept in Dry Storage A before clearing'));
        $this->assertSame(72, $shelf->fresh()->quantity, 'The old figure is kept until real products exist');

        $this->assign($chicken, $shelf, '25');
        $this->actingAs($this->staff)->get(route('storage-locations.show', $shelf))
            ->assertSee('Real products are now assigned.')
            ->assertSee('Clear Legacy Count');

        $clear()->assertSessionHas('success', 'Legacy count cleared. Dry Storage A now shows only its real assigned products.');

        $this->assertNull($shelf->fresh()->quantity);
        $this->assertSame('25.00', $this->stored($chicken, $shelf), 'Real products are not affected');
        $this->assertDatabaseHas('activity_logs', ['module' => 'storage', 'action' => 'legacy_cleared', 'user_id' => $this->staff->id]);
        $this->assertSame(0, ActivityLog::where('module', 'storage')->where('action', 'updated')->count(), 'One clear entry, not a generic update');
        $this->actingAs($this->staff)->get(route('storage-locations.show', $shelf))
            ->assertDontSee('Legacy count only.')
            ->assertDontSee('Clear Legacy Count');
    }

    // ---------- 10. Capacity ----------

    public function test_capacity_usage_only_combines_compatible_units(): void
    {
        $chicken = $this->item(['quantity' => 200]);
        $patties = $this->item(['item_name' => 'Chicken Patties', 'unit' => 'pcs', 'quantity' => 50]);
        $freezer = $this->location('Freezer A', ['capacity' => 100, 'capacity_unit' => 'kg']);
        $small = $this->location('Chest Freezer', ['capacity' => 10, 'capacity_unit' => 'kg']);
        $this->location('Dry Shelf', ['type' => 'Dry Storage']);

        $this->assign($chicken, $freezer, '70');
        $this->actingAs($this->staff)->get(route('storage-locations.index'))->assertSee('70%')->assertSee('70 kg of 100 kg');
        $this->assertSame(0, $this->actingAs($this->staff)->get(route('storage-locations.index'))->viewData('summary')['alerts']);

        // At the 80% warning level
        $this->assign($chicken, $freezer, '15', ['add_to_existing' => '1'])
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'Note: Freezer A is now at 85 kg of 100 kg (85%).'));
        $summary = $this->actingAs($this->staff)->get(route('storage-locations.index'))->viewData('summary');
        $this->assertSame([1, 1], [$summary['alerts'], $summary['capacity_alerts']]);
        $this->actingAs($this->staff)->get(route('storage.monitoring.index'))->assertSee('Freezer A is nearly full: 85 kg of 100 kg (85%).');

        // Over capacity is critical
        $this->assign($chicken, $small, '12');
        $this->actingAs($this->staff)->get(route('storage.monitoring.index'))->assertSee('Chest Freezer is over capacity: 12 kg of 10 kg (120%).');

        $names = fn (array $query) => $this->actingAs($this->staff)->get(route('storage-locations.index', $query))
            ->viewData('locations')->pluck('name')->sort()->values()->all();
        $this->assertSame(['Chest Freezer', 'Freezer A'], $names(['capacity' => 'warning']));
        $this->assertSame(['Dry Shelf'], $names(['capacity' => 'not_set']));

        // Pieces cannot be added to kilograms, so usage becomes unavailable
        $this->assign($patties, $freezer, '50');
        $this->actingAs($this->staff)->get(route('storage-locations.index'))->assertSee('Usage unavailable (mixed units)');
        $this->actingAs($this->staff)->get(route('storage-locations.show', $freezer))
            ->assertSee('Different units cannot be added together, so usage is unavailable.')
            ->assertSeeInOrder(['Stored by unit', '85 kg', '50 pcs']);
        $this->assertSame(['Chest Freezer'], $names(['capacity' => 'warning']));
    }

    // ---------- 11. Temperature monitoring ----------

    public function test_manual_temperature_readings_are_checked_against_limits(): void
    {
        $freezer = $this->location('Freezer A', ['max_temperature' => -18]);
        $shelf = $this->location('Dry Shelf', ['type' => 'Dry Storage']);
        $time = now()->subMinutes(5)->format('Y-m-d\TH:i');
        $record = fn (StorageLocation $location, string $temperature, ?string $at = null) => $this->actingAs($this->staff)
            ->post(route('storage.temperatures.store', $location), ['temperature' => $temperature, 'recorded_at' => $at ?? $time]);

        $this->actingAs($this->staff)->get(route('storage.temperatures.create', $freezer))
            ->assertOk()
            ->assertSee('This is a manual record. The system is not connected to thermometers or sensors.');

        $record($freezer, '-20')
            ->assertRedirect(route('storage.monitoring.index'))
            ->assertSessionHas('success', 'Temperature recorded: -20 °C at Freezer A, within the safe range.');
        $this->assertDatabaseHas('storage_temperature_readings', [
            'storage_location_id' => $freezer->id, 'temperature' => '-20.0', 'status' => 'within', 'max_limit' => '-18.0', 'user_id' => $this->staff->id,
        ]);
        $storageAlerts = fn (User $user) => $user->fresh()->notifications->filter(fn ($note) => $note->data['category'] === 'storage');
        $this->assertCount(0, $storageAlerts($this->admin));

        $record($freezer, '-10')->assertSessionHas('warning', fn ($message) => str_contains($message, '-10 °C is above maximum for Freezer A'));
        $this->assertSame('above', StorageTemperatureReading::latest('id')->value('status'));

        // Other internal users are notified; the person who recorded it is not
        $this->assertCount(1, $storageAlerts($this->admin));
        $this->assertStringContainsString('Freezer A: -10 °C recorded', $storageAlerts($this->admin)->first()->data['message']);
        $this->assertCount(0, $storageAlerts($this->staff));

        $summary = $this->actingAs($this->staff)->get(route('storage-locations.index'))->viewData('summary');
        $this->assertSame(1, $summary['temperature_alerts']);
        $this->actingAs($this->staff)->get(route('storage.monitoring.index'))
            ->assertSee('is above the maximum of -18 °C')
            ->assertSee('The system is not connected to sensors');

        $this->assertDatabaseHas('activity_logs', ['module' => 'storage', 'action' => 'temperature', 'user_id' => $this->staff->id]);

        // Invalid readings
        $record($freezer, '-20', now()->addHour()->format('Y-m-d\TH:i'))->assertSessionHasErrors('recorded_at');
        $record($freezer, '200')->assertSessionHasErrors('temperature');
        $record($freezer, 'cold')->assertSessionHasErrors('temperature');

        // Dry storage does not use temperature records
        $record($shelf, '25')->assertSessionHas('error');
        $this->actingAs($this->staff)->get(route('storage.temperatures.create', $shelf))->assertRedirect(route('storage-locations.show', $shelf));
        $this->assertSame(2, StorageTemperatureReading::count());
    }

    // ---------- 12. Activity history ----------

    public function test_storage_activity_history_records_each_action_and_user(): void
    {
        $chicken = $this->item();

        $this->actingAs($this->admin)->post(route('storage-locations.store'), ['name' => 'Freezer A', 'type' => 'Freezer', 'is_active' => '1', 'max_temperature' => '-18']);
        [$a, $b] = [StorageLocation::firstWhere('name', 'Freezer A'), $this->location('Freezer B')];

        $this->assign($chicken, $a, '20');
        $this->transfer($chicken, $a, $b, '5');
        $this->correct(StorageAssignment::where('storage_location_id', $a->id)->first(), '14');
        $this->actingAs($this->staff)->post(route('storage.temperatures.store', $a), ['temperature' => '-19', 'recorded_at' => now()->format('Y-m-d\TH:i')]);
        $this->actingAs($this->admin)->put(route('storage-locations.update', $b), ['name' => 'Freezer B', 'type' => 'Freezer', 'is_active' => '0', 'version' => $b->fresh()->version()]);

        $this->actingAs($this->staff)->get(route('storage.activity.index'))
            ->assertOk()
            ->assertSeeInOrder([
                'Location deactivated', 'Ada Admin',
                'Temperature recorded', '-19 °C', 'Freezer A', 'Sam Staff',
                'Quantity corrected', 'Frozen Chicken', '-1 kg', 'Freezer A', 'Sam Staff',
                'Inventory transferred', 'Frozen Chicken', '5 kg', 'Freezer A', 'Freezer B', 'Sam Staff',
                'Inventory assigned', 'Frozen Chicken', '+20 kg', 'Freezer A', 'Sam Staff',
                'Location added', 'Freezer A', 'Ada Admin',
            ]);

        $transfers = $this->actingAs($this->staff)->get(route('storage.activity.index', ['action' => 'transferred']))->viewData('activities');
        $this->assertSame(['transferred'], $transfers->pluck('action')->unique()->values()->all());
    }

    // ---------- 13. View Details ----------

    public function test_storage_details_show_the_assigned_inventory_and_stay_read_only(): void
    {
        $chicken = $this->item();
        $wings = $this->item(['item_name' => 'Chicken Wings', 'quantity' => 15]);
        $patties = $this->item(['item_name' => 'Chicken Patties', 'unit' => 'pcs', 'quantity' => 50]);
        $other = $this->item(['item_name' => 'Cola', 'category' => 'Beverage', 'unit' => 'litre', 'quantity' => 10]);
        [$a, $b] = [$this->location('Freezer A'), $this->location('Freezer B')];

        $this->assign($chicken, $a, '20');
        $this->assign($wings, $a, '15');
        $this->assign($patties, $a, '50');
        $this->assign($other, $b, '10');

        $response = $this->actingAs($this->staff)->get(route('storage-locations.show', $a))
            ->assertOk()
            ->assertViewHas('assignments', fn ($rows) => $rows->pluck('inventoryItem.item_name')->all() === ['Chicken Patties', 'Chicken Wings', 'Frozen Chicken'])
            ->assertSeeInOrder(['Chicken Patties', '50', 'pcs', 'Chicken Wings', '15', 'kg', 'Frozen Chicken', '20', 'kg'])
            ->assertSeeInOrder(['Stored by unit', '35 kg', '50 pcs'])
            ->assertSee('Recent inventory movements');

        // Details pages are read-only: actions open their own pages
        $main = str($response->getContent())->after('id="main-content"')->value();
        $this->assertDoesNotMatchRegularExpression('/<input(?![^>]*type="hidden")/', $main);
        $this->assertStringNotContainsString('<select', $main);
        $this->assertStringNotContainsString('<textarea', $main);
    }

    // ---------- Integration with Modules 1, 2 and 4 ----------

    public function test_module_1_stock_edits_cannot_leave_storage_assignments_inconsistent(): void
    {
        $chicken = $this->item();
        $freezer = $this->location('Freezer A');
        $this->assign($chicken, $freezer, '20');
        $form = ['item_name' => 'Frozen Chicken', 'category' => 'Food', 'unit' => 'kg', 'minimum_stock' => 5, 'unit_price' => 12];

        $this->assertErrorContains(
            $this->actingAs($this->staff)->put(route('inventory.update', $chicken->id), $this->inventoryEditForm($chicken, $form + ['quantity' => 15])),
            'quantity', '20 kg of this item is assigned to storage locations'
        );
        $this->assertSame('30.00', $chicken->fresh()->quantity);

        $this->actingAs($this->staff)->put(route('inventory.update', $chicken->id), $this->inventoryEditForm($chicken, $form + ['quantity' => 20]))->assertSessionHasNoErrors();
        $this->assertSame('20.00', $chicken->fresh()->quantity);

        $this->actingAs($this->staff)->put(route('inventory.update', $chicken->id), $this->inventoryEditForm($chicken, ['unit' => 'litre', 'quantity' => 20] + $form))
            ->assertSessionHasErrors('unit');

        $this->actingAs($this->staff)->delete(route('inventory.destroy', $chicken->id))
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'is still assigned to storage locations (20 kg)'));
        $this->assertModelExists($chicken);

        // Once removed from storage it can be deleted; the history keeps its name
        $this->correct(StorageAssignment::first(), '0');
        $this->actingAs($this->staff)->delete(route('inventory.destroy', $chicken->id))->assertRedirect(route('inventory.index'));
        $this->assertModelMissing($chicken);
        $this->assertDatabaseHas('storage_movements', ['item_name' => 'Frozen Chicken', 'inventory_item_id' => null]);
    }

    public function test_received_purchase_stock_can_be_assigned_without_adding_stock_again(): void
    {
        $chicken = $this->item(['quantity' => 0]);
        $freezer = $this->location('Freezer A');
        $supplier = Supplier::create(['name' => 'Fresh Farm']);

        // Approved by the supplier, so it can be received
        $order = $this->orderWithItem([
            'supplier_id' => $supplier->id, 'status' => 'pending', 'approval_status' => 'approved', 'approval_responded_at' => now(),
            'inventory_item_id' => $chicken->id, 'item_name' => 'Frozen Chicken', 'quantity' => 10, 'unit' => 'kg', 'unit_price' => 12,
        ]);

        $this->actingAs($this->staff)->patch(route('purchases.receive', $order))->assertSessionHas('success');
        $this->assertSame('10.00', $chicken->fresh()->quantity);

        $this->actingAs($this->staff)->get(route('purchases.show', $order))
            ->assertOk()
            ->assertSee(e(route('storage.assignments.create', ['inventory_item_id' => $chicken->id, 'quantity' => 10])), false)
            ->assertSee('Assign to storage');

        $this->assign($chicken, $freezer, '10')->assertSessionHasNoErrors();
        $this->assertSame('10.00', $chicken->fresh()->quantity, 'Assigning received stock does not add it again');
        $this->assertSame('10.00', $this->stored($chicken, $freezer));
    }

    public function test_unassigned_inventory_is_listed_from_the_database(): void
    {
        $chicken = $this->item();
        $this->item(['item_name' => 'Burger Buns', 'unit' => 'pcs', 'quantity' => 0]);
        $this->assign($chicken, $this->location('Freezer A'), '25');

        $response = $this->actingAs($this->staff)->get(route('storage.assignments.index'))->assertOk();

        $this->assertSame(['Frozen Chicken'], $response->viewData('unassigned')->pluck('item_name')->all(), 'Items with no stock are not listed');
        $response->assertSeeInOrder(['Unassigned inventory', 'Frozen Chicken', '30 kg', '25 kg', '5 kg'])
            ->assertViewHas('summary', ['assignments' => 1, 'items' => 1, 'unassigned' => 1]);
    }

    // ---------- 14. Search, filters and pagination ----------

    public function test_storage_locations_can_be_filtered_by_assigned_inventory_and_paginated(): void
    {
        $chicken = $this->item();
        $this->assign($chicken, $this->location('Walk-in Freezer'), '5');
        $this->location('Empty Fridge', ['type' => 'Refrigerator']);
        $this->location('Old Shelf', ['type' => 'Dry Storage', 'is_active' => false]);

        $names = fn (array $query) => $this->actingAs($this->staff)->get(route('storage-locations.index', $query))
            ->viewData('locations')->pluck('name')->sort()->values()->all();

        $this->assertSame(['Walk-in Freezer'], $names(['stock' => 'with']));
        $this->assertSame(['Empty Fridge', 'Old Shelf'], $names(['stock' => 'without']));
        $this->assertSame(['Empty Fridge'], $names(['stock' => 'without', 'status' => 'active']));
        $this->assertSame(['Walk-in Freezer'], $names(['search' => 'walk', 'type' => 'Freezer']));
        $this->assertSame(['Empty Fridge', 'Old Shelf', 'Walk-in Freezer'], $names(['stock' => 'bogus', 'capacity' => 'bogus']));

        foreach (range(1, 11) as $number) {
            $this->location("Shelf {$number}", ['type' => 'Dry Storage']);
        }

        // 12 dry storage locations, 10 per page: page 2 keeps the filter and holds 2
        $response = $this->actingAs($this->staff)->get(route('storage-locations.index', ['type' => 'Dry Storage', 'page' => 2]));
        $page = $response->viewData('locations');
        $this->assertSame([12, 2, 2], [$page->total(), $page->currentPage(), $page->count()]);
        $this->assertStringContainsString('type=Dry%20Storage', $page->url(1));
    }

    public function test_locations_holding_stock_or_temperature_history_cannot_be_deleted(): void
    {
        $chicken = $this->item();
        [$a, $b] = [$this->location('Freezer A'), $this->location('Freezer B')];
        $this->assign($chicken, $a, '5');
        StorageTemperatureReading::create(['storage_location_id' => $b->id, 'temperature' => -18, 'recorded_at' => now(), 'status' => 'no_limits']);

        $this->assertErrorContains($this->actingAs($this->staff)->delete(route('storage-locations.destroy', $a)), 'location', 'inventory is assigned to it');
        $this->assertErrorContains($this->actingAs($this->staff)->delete(route('storage-locations.destroy', $b)), 'location', 'Deactivate the location instead');
        $this->assertModelExists($a);
        $this->assertModelExists($b);
    }

    // ---------- 15. Access control ----------

    public function test_only_administrators_and_staff_can_use_storage_management(): void
    {
        $chicken = $this->item();
        [$a, $b] = [$this->location('Freezer A'), $this->location('Freezer B')];
        $this->assign($chicken, $a, '10');
        $assignment = StorageAssignment::first();

        $supplierRecord = Supplier::create(['name' => 'Fresh Farm']);
        $supplier = User::factory()->create();
        $supplier->forceFill(['role' => 'supplier', 'supplier_id' => $supplierRecord->id])->save();

        $pages = [
            route('storage-locations.index'), route('storage-locations.show', $a), route('storage-locations.edit', $a),
            route('storage.assignments.index'), route('storage.assignments.create'), route('storage.assignments.edit', $assignment),
            route('storage.transfers.index'), route('storage.transfers.create'),
            route('storage.monitoring.index'), route('storage.temperatures.create', $a), route('storage.activity.index'),
        ];

        foreach ($pages as $url) {
            $this->actingAs($this->admin)->get($url)->assertOk();
            $this->actingAs($this->staff)->get($url)->assertOk();
            $this->actingAs($supplier->fresh())->get($url)->assertRedirect(route('supplier.dashboard'));
        }

        // Changes from a supplier account are refused (403) before they reach the controller
        $this->actingAs($supplier->fresh())->post(route('storage.transfers.store'), [
            'inventory_item_id' => $chicken->id, 'from_location_id' => $a->id, 'to_location_id' => $b->id,
            'quantity' => 5, 'request_token' => (string) Str::uuid(),
        ])->assertForbidden();
        $this->actingAs($supplier->fresh())->delete(route('storage-locations.destroy', $b))->assertForbidden();
        $this->actingAs($supplier->fresh())->post(route('storage.temperatures.store', $a), ['temperature' => '-18', 'recorded_at' => now()->format('Y-m-d\TH:i')])->assertForbidden();
        $this->actingAs($supplier->fresh())->delete(route('storage.assignments.destroy', $assignment))->assertForbidden();
        $this->actingAs($supplier->fresh())->patch(route('storage-locations.legacy.clear', $a))->assertForbidden();
        $this->assertModelExists($assignment);
        $this->assertSame('10.00', $this->stored($chicken, $a));
        $this->assertModelExists($b);
        $this->assertSame(0, StorageTemperatureReading::count());

        // The gate is checked on the server, not only by hiding buttons
        $this->assertTrue(Gate::forUser($this->admin)->allows('manage-storage'));
        $this->assertTrue(Gate::forUser($this->staff)->allows('manage-storage'));
        $this->assertFalse(Gate::forUser($supplier)->allows('manage-storage'));

        // Guests are sent to the login page; forms are CSRF protected by the web middleware
        auth()->logout();
        $this->get(route('storage.monitoring.index'))->assertRedirect(route('login'));
        $this->post(route('storage.assignments.store'))->assertRedirect(route('login'));
    }

    // ---------- Performance: no N+1 queries ----------

    public function test_storage_pages_use_the_same_number_of_queries_however_many_locations_exist(): void
    {
        $addLocations = function (int $count, int $offset) {
            foreach (range(1, $count) as $number) {
                $item = $this->item(['item_name' => 'Item ' . ($offset + $number)]);
                $location = $this->location('Location ' . ($offset + $number), ['capacity' => 100, 'capacity_unit' => 'kg', 'max_temperature' => -18]);
                $this->assign($item, $location, '5');
                $this->actingAs($this->staff)->post(route('storage.temperatures.store', $location), ['temperature' => '-20', 'recorded_at' => now()->format('Y-m-d\TH:i')]);
            }
        };

        $countQueries = function (string $url) {
            $this->actingAs($this->staff)->get($url)->assertOk();   // warm up (session, view cache)
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->staff)->get($url)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $urls = [
            route('storage-locations.index'), route('storage.assignments.index'), route('storage.transfers.index'),
            route('storage.monitoring.index'), route('storage.activity.index'),
        ];

        $addLocations(2, 0);
        $few = array_map($countQueries, $urls);

        $addLocations(8, 2);
        $many = array_map($countQueries, $urls);

        $this->assertSame($few, $many, 'Query counts must not grow with the number of rows (no N+1 queries)');
    }
}
