<?php

namespace Tests\Feature\Storage;

use App\Http\Requests\Storage\StorageLocationRequest;
use App\Models\ActivityLog;
use App\Models\StorageLocation;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\WorksWithStorage;
use Tests\TestCase;

/**
 * Module 3 reliability, scenarios 4.1.1 (creation and updating) and 4.3.1
 * (invalid input); tactics 1 (input validation) and 2 (database
 * transactions) for storage locations.
 *
 * Every save is read back from the database: a success message alone is not
 * accepted as proof. Every refused save is checked against a snapshot of all
 * storage records, the stock and the activity log.
 */
class StorageLocationReliabilityTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithStorage;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => 'staff', 'name' => 'Sam Staff']);
    }

    private function validLocation(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Walk-in Freezer', 'type' => 'Freezer', 'is_active' => '1', 'description' => 'Back kitchen',
            'quantity' => '', 'capacity' => '250.5', 'capacity_unit' => 'kg', 'min_temperature' => '-25', 'max_temperature' => '-18.5',
        ];
    }

    // ---------- 4.1.1 Creation and updating ----------

    public function test_a_created_location_is_saved_with_every_field_and_logged_once(): void
    {
        $this->actingAs($this->staff)->post(route('storage-locations.store'), $this->validLocation())
            ->assertRedirect(route('storage-locations.index'))
            ->assertSessionHas('success', 'Storage location created successfully.');

        // Read back from the database, not from the response
        $row = (array) DB::table('storage_locations')->sole();
        $this->assertSame(
            ['Walk-in Freezer', 'Freezer', 1, 'Back kitchen', null, '250.50', 'kg', '-25.0', '-18.5'],
            [$row['name'], $row['type'], (int) $row['is_active'], $row['description'], $row['quantity'], $row['capacity'], $row['capacity_unit'], $row['min_temperature'], $row['max_temperature']]
        );

        $log = ActivityLog::where('module', 'storage')->sole();
        $this->assertSame(['created', $this->staff->id, $row['id']], [$log->action, $log->user_id, $log->subject_id]);

        // The overview and the details page show what was saved
        $this->actingAs($this->staff)->get(route('storage-locations.index'))->assertOk()->assertSee('Walk-in Freezer');
        $this->actingAs($this->staff)->get(route('storage-locations.show', $row['id']))->assertOk()->assertSee('250.5 kg')->assertSee('-25 °C to -18.5 °C');
    }

    public function test_an_update_through_the_edit_form_saves_every_changed_field(): void
    {
        $location = $this->location('Walk-in Freezer', ['capacity' => 100, 'capacity_unit' => 'kg', 'max_temperature' => -18]);

        $form = $this->actingAs($this->staff)->openLocationEditForm($location);
        $this->assertSame($location->version(), $form['version'], 'The edit form carries the version it was opened with.');

        $this->put(route('storage-locations.update', $location), array_merge($form, [
            'name' => 'Main Chiller', 'type' => 'Refrigerator', 'is_active' => '0', 'description' => 'Moved to the front',
            'capacity' => '80', 'capacity_unit' => 'litre', 'min_temperature' => '1', 'max_temperature' => '4',
        ]))->assertRedirect(route('storage-locations.index'))->assertSessionHas('success', 'Storage location updated successfully.');

        $location->refresh();
        $this->assertSame(
            ['Main Chiller', 'Refrigerator', false, 'Moved to the front', '80.00', 'litre', '1.0', '4.0'],
            [$location->name, $location->type, $location->is_active, $location->description, $location->capacity, $location->capacity_unit, $location->min_temperature, $location->max_temperature]
        );
        $this->assertDatabaseHas('activity_logs', ['module' => 'storage', 'action' => 'deactivated', 'subject_id' => $location->id, 'user_id' => $this->staff->id]);

        // Switching to a type without temperature monitoring clears the limits
        $this->put(route('storage-locations.update', $location), array_merge($this->openLocationEditForm($location), [
            'type' => 'Dry Storage', 'min_temperature' => '', 'max_temperature' => '',
        ]))->assertRedirect(route('storage-locations.index'));
        $this->assertSame(['Dry Storage', null, null], [$location->fresh()->type, $location->fresh()->min_temperature, $location->fresh()->max_temperature]);
    }

    // ---------- 4.3.1 Invalid input (Tactic 1) ----------

    public function test_invalid_new_locations_are_refused_with_a_message_and_nothing_is_saved(): void
    {
        $this->location('Dry Shelf', ['type' => 'Dry Storage']);
        $before = $this->storageSnapshot();

        $cases = [
            'empty name' => [['name' => ''], 'name', 'required'],
            'blank name' => [['name' => '   '], 'name', 'required'],
            'name with numbers' => [['name' => 'Freezer 2'], 'name', 'cannot contain numbers'],
            'name too long' => [['name' => str_repeat('a', 256)], 'name', '255'],
            'name as an array' => [['name' => ['Freezer']], 'name', 'string'],
            'duplicate name' => [['name' => 'Dry Shelf'], 'name', 'already uses this name'],
            'unknown type' => [['type' => 'Garage'], 'type', 'listed storage types'],
            'type as an array' => [['type' => ['Freezer']], 'type', 'listed storage types'],
            'invalid status' => [['is_active' => 'maybe'], 'is_active', 'status'],
            'missing status' => [['is_active' => null], 'is_active', 'status'],
            'description too long' => [['description' => str_repeat('d', 1001)], 'description', '1000'],
            'negative capacity' => [['capacity' => '-5'], 'capacity', 'greater than zero'],
            'zero capacity' => [['capacity' => '0'], 'capacity', 'greater than zero'],
            'capacity in words' => [['capacity' => 'ten'], 'capacity', 'number'],
            'capacity with three decimals' => [['capacity' => '1.234'], 'capacity', 'decimal'],
            'capacity without unit' => [['capacity_unit' => ''], 'capacity_unit', 'Choose the unit'],
            'unknown capacity unit' => [['capacity_unit' => 'boxes'], 'capacity_unit', 'kg, litre or pcs'],
            'fractional legacy count' => [['quantity' => '2.5'], 'quantity', 'whole number'],
            'negative legacy count' => [['quantity' => '-1'], 'quantity', 'at least 0'],
            'temperature out of range' => [['min_temperature' => '-100'], 'min_temperature', 'between'],
            'maximum below minimum' => [['min_temperature' => '-10', 'max_temperature' => '-20'], 'max_temperature', 'same as or higher'],
            'temperature in words' => [['max_temperature' => 'cold'], 'max_temperature', 'number'],
            'limits on dry storage' => [['type' => 'Dry Storage'], 'min_temperature', 'only used for Freezer and Refrigerator'],
        ];

        foreach ($cases as $case => [$changes, $field, $message]) {
            $response = $this->actingAs($this->staff)
                ->from(route('storage-locations.create'))
                ->post(route('storage-locations.store'), array_merge($this->validLocation(), $changes));

            $response->assertRedirect(route('storage-locations.create'));
            $response->assertSessionHasErrors($field);
            $this->assertStringContainsString($message, session('errors')->first($field), "Message for: {$case}");
            $this->assertSame($before, $this->storageSnapshot(), "Nothing may be saved for: {$case}");
        }
    }

    public function test_an_invalid_update_leaves_every_field_of_the_location_unchanged(): void
    {
        $location = $this->location('Walk-in Freezer', ['capacity' => 100, 'capacity_unit' => 'kg', 'min_temperature' => -25, 'max_temperature' => -18, 'description' => 'Back kitchen']);
        $form = $this->actingAs($this->staff)->openLocationEditForm($location);
        $before = $this->storageSnapshot();

        // Valid changes to some fields together with one invalid field: the
        // valid changes must not be saved either
        $invalid = [
            ['is_active' => 'maybe'],
            ['name' => ''],
            ['capacity' => '-1'],
            ['type' => 'Garage'],
            ['max_temperature' => '-30'],
            ['name' => ['Freezer']],
        ];

        foreach ($invalid as $change) {
            $this->from(route('storage-locations.edit', $location))
                ->put(route('storage-locations.update', $location), array_merge($form, ['description' => 'Changed', 'capacity' => '150'], $change))
                ->assertRedirect(route('storage-locations.edit', $location))
                ->assertSessionHasErrors(array_key_first($change));

            $this->assertSame($before, $this->storageSnapshot(), 'Refused update changed something: ' . json_encode($change));
        }

        // The form shows the error and keeps what was typed
        $this->get(route('storage-locations.edit', $location))->assertOk()->assertSee('Changed');
    }

    public function test_the_database_itself_refuses_duplicate_names_and_unknown_references(): void
    {
        $item = $this->item();
        $location = $this->location('Freezer A');

        // Layer below the form validation: unique index on the name
        try {
            DB::transaction(fn () => DB::table('storage_locations')->insert(['name' => 'Freezer A', 'type' => 'Freezer', 'is_active' => 1]));
            $this->fail('The unique index should refuse a second location with the same name.');
        } catch (UniqueConstraintViolationException) {
        }

        // Unique (item, location): an item has at most one row per location
        DB::table('storage_assignments')->insert(['inventory_item_id' => $item->id, 'storage_location_id' => $location->id, 'quantity' => 1]);

        try {
            DB::transaction(fn () => DB::table('storage_assignments')->insert(['inventory_item_id' => $item->id, 'storage_location_id' => $location->id, 'quantity' => 2]));
            $this->fail('The unique index should refuse a second assignment of the item to the same location.');
        } catch (UniqueConstraintViolationException) {
        }

        // Foreign keys: no assignment to a location or item that does not exist
        foreach ([['inventory_item_id' => $item->id, 'storage_location_id' => 999999], ['inventory_item_id' => 999999, 'storage_location_id' => $location->id]] as $row) {
            try {
                DB::transaction(fn () => DB::table('storage_assignments')->insert($row + ['quantity' => 1]));
                $this->fail('The foreign key should refuse ' . json_encode($row));
            } catch (QueryException $e) {
                $this->assertStringContainsString('foreign key constraint fails', $e->getMessage());
            }
        }

        $this->assertSame(1, DB::table('storage_locations')->count());
        $this->assertSame(['1.00'], DB::table('storage_assignments')->pluck('quantity')->all());
    }

    // ---------- Updating safely when others change the location ----------

    public function test_a_save_from_a_form_opened_before_another_change_is_refused_and_the_form_reloaded(): void
    {
        $location = $this->location('Walk-in Freezer', ['capacity' => 100, 'capacity_unit' => 'kg']);
        $samsForm = $this->actingAs($this->staff)->openLocationEditForm($location);

        // Someone else saves first (from their own up-to-date form)
        $other = User::factory()->create(['role' => 'admin']);
        $this->actingAs($other)->put(route('storage-locations.update', $location), array_merge($this->openLocationEditForm($location), ['capacity' => '120']))
            ->assertSessionHas('success');

        // Sam's save from the older form would silently undo it: refused
        $this->actingAs($this->staff)->put(route('storage-locations.update', $location), array_merge($samsForm, ['description' => 'Sam was here']))
            ->assertRedirect(route('storage-locations.edit', $location))
            ->assertSessionHas('error', StorageLocationRequest::CHANGED_MEANWHILE);

        $location->refresh();
        $this->assertSame(['120.00', null], [$location->capacity, $location->description]);

        // The reloaded form shows the current values; saving from it works
        $this->put(route('storage-locations.update', $location), array_merge($this->openLocationEditForm($location), ['description' => 'Sam was here']))
            ->assertSessionHas('success');
        $this->assertSame(['120.00', 'Sam was here'], [$location->fresh()->capacity, $location->fresh()->description]);
    }

    public function test_an_edit_without_a_valid_version_reopens_the_current_form_and_changes_nothing(): void
    {
        $location = $this->location('Walk-in Freezer');
        $before = $this->storageSnapshot();
        $form = $this->actingAs($this->staff)->openLocationEditForm($location);

        foreach ([null, '', 'abc', ['x'], str_repeat('0', 64)] as $version) {
            $data = array_merge($form, ['description' => 'Changed']);
            $version === null ? $data = array_diff_key($data, ['version' => true]) : $data['version'] = $version;

            $this->put(route('storage-locations.update', $location), $data)
                ->assertRedirect(route('storage-locations.edit', $location));

            $this->assertContains(session('error'), [StorageLocationRequest::OUTDATED_FORM, StorageLocationRequest::CHANGED_MEANWHILE], 'Version: ' . json_encode($version));
            $this->assertSame($before, $this->storageSnapshot());
        }
    }

    public function test_saving_a_location_someone_else_deleted_explains_it_and_creates_nothing(): void
    {
        $location = $this->location('Walk-in Freezer');
        $form = $this->actingAs($this->staff)->openLocationEditForm($location);
        $this->delete(route('storage-locations.destroy', $location))->assertSessionHas('success');

        // Route model binding no longer finds it: 404, and no new row appears
        $this->put(route('storage-locations.update', $location), $form)->assertNotFound();
        $this->assertSame(0, StorageLocation::count());

        // Deleted between the binding and the locked read inside the update
        $other = $this->location('Dry Shelf', ['type' => 'Dry Storage']);
        $form = $this->openLocationEditForm($other);
        $deleted = false;

        DB::connection()->beforeExecuting(function (string $sql) use (&$deleted, $other) {
            if (! $deleted && str_ends_with(trim($sql), 'for update') && str_contains($sql, '`storage_locations`')) {
                $deleted = true;
                DB::table('storage_locations')->where('id', $other->id)->delete();
            }
        });

        $this->put(route('storage-locations.update', $other), array_merge($form, ['description' => 'x']))
            ->assertRedirect(route('storage-locations.index'))
            ->assertSessionHas('error', 'Dry Shelf was deleted by someone else, so your changes were not saved.');
        $this->assertSame(0, StorageLocation::count());
    }

    // The real two-session race is in StorageConcurrencyTest. Here the clash
    // is injected on the same connection, inside the request's transaction,
    // to check how the controller handles the unique index refusing the row.
    public function test_a_name_taken_at_the_same_moment_gives_a_form_error_instead_of_a_crash(): void
    {
        // Validation passes; the same name is inserted just before this
        // request writes: the database's unique index refuses the row
        $inserted = false;

        DB::connection()->beforeExecuting(function (string $sql) use (&$inserted) {
            if (! $inserted && str_starts_with($sql, 'insert into `storage_locations`')) {
                $inserted = true;
                DB::table('storage_locations')->insert(['name' => 'Walk-in Freezer', 'type' => 'Dry Storage', 'is_active' => 1]);
            }
        });

        $this->actingAs($this->staff)->from(route('storage-locations.create'))
            ->post(route('storage-locations.store'), $this->validLocation())
            ->assertRedirect(route('storage-locations.create'))
            ->assertSessionHasErrors(['name' => 'Another storage location already uses this name.']);

        // The whole transaction was rolled back: no location from this
        // request and no activity entry for it (the injected row was in the
        // same transaction, so it went too)
        $this->assertSame(0, StorageLocation::where('type', 'Freezer')->count());
        $this->assertSame(0, ActivityLog::count());
    }

    public function test_deleting_a_location_twice_does_not_fail_or_change_anything_else(): void
    {
        $keep = $this->location('Dry Shelf', ['type' => 'Dry Storage']);
        $location = $this->location('Walk-in Freezer');

        $this->actingAs($this->staff)->delete(route('storage-locations.destroy', $location))
            ->assertSessionHas('success', 'Storage location deleted successfully.');
        $afterFirst = $this->storageSnapshot();

        // Double click, or a second tab
        $this->delete(route('storage-locations.destroy', $location))
            ->assertRedirect(route('storage-locations.index'))
            ->assertSessionHas('success', 'This storage location was already deleted. Nothing else was changed.');

        $this->assertSame($afterFirst, $this->storageSnapshot());
        $this->assertModelExists($keep);
        $this->assertSame(1, ActivityLog::where('action', 'deleted')->count());

        // Other missing pages still answer 404
        $this->get(route('storage-locations.show', $location))->assertNotFound();
    }

    public function test_assignment_quantities_are_validated_before_anything_is_saved(): void
    {
        $item = $this->item(['quantity' => 30]);
        $pieces = $this->item(['item_name' => 'Burger Buns', 'unit' => 'pcs', 'quantity' => 40]);
        $freezer = $this->location('Freezer A');
        $before = $this->storageSnapshot();

        foreach (['', '0', '-5', 'abc', '1.234', '31', ['5']] as $quantity) {
            $this->assign($item, $freezer, $quantity)->assertSessionHasErrors('quantity');
        }

        $this->assign($pieces, $freezer, '2.5')->assertSessionHasErrors('quantity');
        $this->assign($item, $freezer, '5', ['inventory_item_id' => 999999])->assertSessionHasErrors('inventory_item_id');
        $this->assign($item, $freezer, '5', ['storage_location_id' => 'abc'])->assertSessionHasErrors('storage_location_id');
        $this->assign($item, $freezer, '5', ['request_token' => 'not-a-token'])->assertSessionHasErrors('request_token');

        $this->assertSame($before, $this->storageSnapshot());

        // A valid one then goes through
        $this->assign($item, $freezer, '5', ['request_token' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame('5.00', $this->stored($item, $freezer));
    }
}
