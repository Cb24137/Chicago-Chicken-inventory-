<?php

namespace Tests\Feature\Storage;

use App\Models\StorageAssignment;
use App\Models\StorageMovement;
use App\Models\User;
use App\Support\DatabaseFailure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PDOException;
use Tests\Concerns\WorksWithStorage;
use Tests\TestCase;

/**
 * Module 3 reliability, scenario 4.4.1 (recovery from a failed operation);
 * tactics 2 and 8 (transactions and rollback) and 7 (exception handling).
 *
 * Failure injection: just before a chosen SQL statement runs, the test
 * throws the QueryException MySQL would give for a full disk (error 1030).
 * The statement is usually the LAST write of the operation (its activity
 * log entry), so every earlier write of the same operation has already
 * happened and must be rolled back.
 *
 * After each failure the test checks, from the database, that every storage
 * table, the Module 1 stock, the activity log and the notifications are
 * exactly as before; that the user is sent back to the form with a plain
 * message and their input; that the error was still reported (logged); and
 * that submitting the same form again then works, once.
 */
class StorageFailureRecoveryTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithStorage;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => 'staff']);
    }

    // Throw a database error just before the first statement matching
    // $sqlStart (only once: the retry afterwards runs normally)
    private function failBefore(string $sqlStart): void
    {
        $failed = false;

        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$failed, $sqlStart) {
            if (! $failed && str_starts_with($sql, $sqlStart)) {
                $failed = true;

                throw new QueryException('mysql', $sql, $bindings, new PDOException(
                    'SQLSTATE[HY000]: General error: 1030 Got error 28 "No space left on device" from storage engine InnoDB'
                ));
            }
        });
    }

    private function assertNothingSavedAndToldSo(TestResponse $response, string $form, array $before): void
    {
        $response->assertRedirect($form)->assertSessionHas('error', DatabaseFailure::NOTHING_SAVED);
        $this->assertSame($before, $this->storageSnapshot(), 'A failed operation left a partial change behind.');
        Exceptions::assertReported(fn (QueryException $e) => str_contains($e->getMessage(), 'No space left on device'));
    }

    public function test_a_failed_assignment_saves_nothing_and_can_be_submitted_again(): void
    {
        Exceptions::fake();
        $item = $this->item();
        $freezer = $this->location('Freezer A');
        $before = $this->storageSnapshot();
        $form = ['request_token' => (string) Str::uuid(), 'notes' => 'Delivery'];

        // The assignment row and the movement row are written, then the log entry fails
        $this->failBefore('insert into `activity_logs`');
        $response = $this->actingAs($this->staff)->from(route('storage.assignments.create'))->post(route('storage.assignments.store'), $form + [
            'inventory_item_id' => $item->id, 'storage_location_id' => $freezer->id, 'quantity' => '12.5',
        ]);
        $this->assertNothingSavedAndToldSo($response, route('storage.assignments.create'), $before);
        $this->assertSame('12.5', session()->getOldInput('quantity'), 'The form keeps what was typed.');

        // The same form (same token) submitted again: processed, once
        $this->assign($item, $freezer, '12.5', $form)->assertSessionHas('success');
        $this->assign($item, $freezer, '12.5', $form)->assertSessionHas('success');
        $this->assertSame('12.50', $this->stored($item, $freezer));
        $this->assertSame(1, StorageMovement::count());
        $this->assertSame('30.00', $item->fresh()->quantity, 'Module 1 stock is never changed by storage.');
    }

    public function test_a_transfer_that_fails_part_way_leaves_both_locations_unchanged(): void
    {
        Exceptions::fake();
        $item = $this->item();
        [$a, $b] = [$this->location('Freezer A'), $this->location('Freezer B')];
        $this->assign($item, $a, '20');
        $before = $this->storageSnapshot();
        $token = (string) Str::uuid();

        // Failure points: after the source is reduced; after the destination row is created
        foreach (['insert into `storage_assignments`', 'insert into `storage_movements`', 'insert into `activity_logs`'] as $point) {
            $this->failBefore($point);
            $response = $this->actingAs($this->staff)->from(route('storage.transfers.create'))
                ->post(route('storage.transfers.store'), ['inventory_item_id' => $item->id, 'from_location_id' => $a->id, 'to_location_id' => $b->id, 'quantity' => '8', 'request_token' => $token]);

            $this->assertNothingSavedAndToldSo($response, route('storage.transfers.create'), $before);
            $this->assertSame(['20.00', null], [$this->stored($item, $a), $this->stored($item, $b)], "Failure before: {$point}");
        }

        $this->transfer($item, $a, $b, '8', ['request_token' => $token])->assertSessionHas('success');
        $this->assertSame(['12.00', '8.00'], [$this->stored($item, $a), $this->stored($item, $b)]);
    }

    public function test_a_failed_correction_or_removal_keeps_the_recorded_quantity(): void
    {
        Exceptions::fake();
        $item = $this->item();
        $freezer = $this->location('Freezer A');
        $this->assign($item, $freezer, '20');
        $assignment = StorageAssignment::sole();
        $before = $this->storageSnapshot();

        $this->failBefore('insert into `activity_logs`');
        $response = $this->actingAs($this->staff)->from(route('storage.assignments.edit', $assignment))
            ->put(route('storage.assignments.update', $assignment), ['quantity' => '15', 'reason' => 'Count', 'request_token' => (string) Str::uuid()]);
        $this->assertNothingSavedAndToldSo($response, route('storage.assignments.edit', $assignment), $before);

        // Remove (correct to 0) deletes the row first: the delete is undone too
        $this->failBefore('insert into `activity_logs`');
        $response = $this->actingAs($this->staff)->from(route('storage-locations.show', $freezer))
            ->delete(route('storage.assignments.destroy', $assignment));
        $this->assertNothingSavedAndToldSo($response, route('storage-locations.show', $freezer), $before);
        $this->assertModelExists($assignment);

        $this->correct($assignment, '15')->assertSessionHas('success');
        $this->assertSame('15.00', $this->stored($item, $freezer));
    }

    public function test_failed_location_changes_are_rolled_back_with_their_history_entry(): void
    {
        Exceptions::fake();
        $location = $this->location('Walk-in Freezer', ['quantity' => 12]);
        $other = $this->location('Spare Freezer');
        $item = $this->item();
        $this->assign($item, $location, '5');
        $before = $this->storageSnapshot();

        // Create: the location row is inserted, then its activity entry fails
        $this->failBefore('insert into `activity_logs`');
        $response = $this->actingAs($this->staff)->from(route('storage-locations.create'))
            ->post(route('storage-locations.store'), ['name' => 'Dry Store', 'type' => 'Dry Storage', 'is_active' => '1']);
        $this->assertNothingSavedAndToldSo($response, route('storage-locations.create'), $before);
        $this->assertSame('Dry Store', session()->getOldInput('name'));

        // Update
        $form = $this->openLocationEditForm($other);
        $this->failBefore('insert into `activity_logs`');
        $response = $this->from(route('storage-locations.edit', $other))
            ->put(route('storage-locations.update', $other), array_merge($form, ['name' => 'Renamed Freezer', 'is_active' => '0']));
        $this->assertNothingSavedAndToldSo($response, route('storage-locations.edit', $other), $before);

        // Delete
        $this->failBefore('insert into `activity_logs`');
        $response = $this->from(route('storage-locations.index'))->delete(route('storage-locations.destroy', $other));
        $this->assertNothingSavedAndToldSo($response, route('storage-locations.index'), $before);
        $this->assertModelExists($other);

        // Clear the legacy count
        $this->failBefore('insert into `activity_logs`');
        $response = $this->from(route('storage-locations.show', $location))->patch(route('storage-locations.legacy.clear', $location));
        $this->assertNothingSavedAndToldSo($response, route('storage-locations.show', $location), $before);
        $this->assertSame(12, (int) $location->fresh()->quantity);

        // Each one works when submitted again
        $this->put(route('storage-locations.update', $other), array_merge($this->openLocationEditForm($other), ['name' => 'Renamed Freezer']))->assertSessionHas('success');
        $this->patch(route('storage-locations.legacy.clear', $location))->assertSessionHas('success');
        $this->assertSame(['Renamed Freezer', null], [$other->fresh()->name, $location->fresh()->quantity]);
    }

    public function test_stock_assigned_while_a_location_is_deleted_is_caught_by_the_foreign_key(): void
    {
        $item = $this->item();
        $location = $this->location('Walk-in Freezer');

        // The checks found the location empty; stock arrives just before the
        // delete runs. MySQL refuses the delete (error 1451), for real.
        $assigned = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$assigned, $item, $location) {
            if (! $assigned && str_starts_with($sql, 'delete from `storage_locations`')) {
                $assigned = true;
                DB::table('storage_assignments')->insert(['inventory_item_id' => $item->id, 'storage_location_id' => $location->id, 'quantity' => 3]);
            }
        });

        $this->actingAs($this->staff)->from(route('storage-locations.index'))
            ->delete(route('storage-locations.destroy', $location))
            ->assertRedirect(route('storage-locations.index'))
            ->assertSessionHasErrors(['location' => 'This location is referenced by other records.']);

        $this->assertModelExists($location);
        $this->assertSame(0, DB::table('activity_logs')->where('action', 'deleted')->count());
    }

    public function test_a_failed_temperature_reading_leaves_no_reading_warning_or_history(): void
    {
        Exceptions::fake();
        User::factory()->create(['role' => 'admin']);
        $freezer = $this->location('Walk-in Freezer', ['min_temperature' => -25, 'max_temperature' => -18]);
        $before = $this->storageSnapshot();
        $form = ['temperature' => '-5', 'recorded_at' => now()->format('Y-m-d\TH:i')];

        // The reading and its warning notifications are written, then the history entry fails
        $this->failBefore('insert into `activity_logs`');
        $response = $this->actingAs($this->staff)->from(route('storage.temperatures.create', $freezer))
            ->post(route('storage.temperatures.store', $freezer), $form);
        $this->assertNothingSavedAndToldSo($response, route('storage.temperatures.create', $freezer), $before);
        $this->assertSame(0, DB::table('notifications')->count());

        $this->post(route('storage.temperatures.store', $freezer), $form)->assertSessionHas('warning');
        $this->assertSame(1, DB::table('storage_temperature_readings')->count());
        $this->assertGreaterThan(0, DB::table('notifications')->count());
    }

    public function test_database_errors_on_storage_pages_are_logged_and_show_no_sql_or_settings(): void
    {
        Exceptions::fake();
        config(['app.debug' => false]);
        $item = $this->item();
        $freezer = $this->location('Freezer A');

        $this->failBefore('insert into `activity_logs`');
        $response = $this->actingAs($this->staff)->from(route('storage.assignments.create'))
            ->followingRedirects()
            ->post(route('storage.assignments.store'), ['inventory_item_id' => $item->id, 'storage_location_id' => $freezer->id, 'quantity' => '5', 'request_token' => (string) Str::uuid()]);

        $response->assertOk()->assertSee(DatabaseFailure::NOTHING_SAVED);
        // (The host is not checked: 127.0.0.1 is also in the page's own links)
        foreach (['SQLSTATE', 'insert into', 'activity_logs', 'No space left', config('database.connections.mysql.database'), 'Connection: mysql'] as $secret) {
            $response->assertDontSee($secret, false);
        }

        Exceptions::assertReported(QueryException::class);
        $this->assertSame(0, StorageAssignment::count());
    }

    public function test_validation_and_business_rule_failures_are_not_turned_into_database_errors(): void
    {
        Exceptions::fake();
        $item = $this->item(['quantity' => 10]);
        $freezer = $this->location('Freezer A');

        // More than the stock: the rule's own message, not the database message
        $this->assign($item, $freezer, '11')->assertSessionHasErrors('quantity')->assertSessionMissing('error');
        Exceptions::assertNothingReported();
    }
}
