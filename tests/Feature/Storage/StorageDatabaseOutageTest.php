<?php

namespace Tests\Feature\Storage;

use App\Models\InventoryItem;
use App\Models\StorageLocation;
use App\Models\StorageMovement;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\WorksWithStorage;
use Tests\TestCase;

/**
 * Module 3 reliability, scenarios 4.2.1 (access) and 4.2.2 (database
 * interruption); tactic 7 (exception handling).
 *
 * Two kinds of interruption, both real:
 *  - MySQL unreachable: the connection is pointed at port 1, where nothing
 *    listens (the same error as XAMPP MySQL being stopped);
 *  - connection lost in the middle of a request: a second session KILLs the
 *    request's own MySQL connection just before one of its statements.
 *
 * The XAMPP MySQL service itself is never stopped. Because the request's
 * connection is really killed, this class cannot use RefreshDatabase (its
 * wrapping transaction would be lost with it). It uses the test database
 * only, records the highest id of each table first and deletes every row it
 * added afterwards.
 */
class StorageDatabaseOutageTest extends TestCase
{
    use WorksWithStorage;

    private const TABLES = ['activity_logs', 'notifications', 'storage_temperature_readings', 'storage_movements', 'storage_assignments', 'storage_locations', 'inventory_items', 'users'];

    private User $staff;
    private array $highestIds = [];

    protected function setUp(): void
    {
        parent::setUp();   // refuses any database not ending in _test

        if (! Schema::hasTable('storage_movements')) {
            Artisan::call('migrate');
        }

        foreach (self::TABLES as $table) {
            $this->highestIds[$table] = DB::table($table)->max('id') ?? 0;
        }

        $this->staff = User::factory()->create(['role' => 'staff']);
    }

    protected function tearDown(): void
    {
        $this->startDatabase();

        $database = DB::connection()->getDatabaseName();
        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException("Refusing to clean up \"{$database}\".");
        }

        // Children first: delete only the rows this test added
        foreach (self::TABLES as $table) {
            DB::table($table)->where('id', '>', $this->highestIds[$table])->delete();
        }

        parent::tearDown();
    }

    private function stopDatabase(): void
    {
        config(['database.connections.mysql.port' => 1]);
        DB::purge('mysql');
    }

    private function startDatabase(): void
    {
        config(['database.connections.mysql.port' => env('DB_PORT', 3306)]);
        DB::purge('mysql');
        DB::purge('killer');
    }

    // Just before the first statement starting with $sqlStart, kill this
    // connection from a second MySQL session
    private function killConnectionBefore(string $sqlStart): void
    {
        config(['database.connections.killer' => config('database.connections.mysql')]);
        $connectionId = DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
        $killed = false;

        DB::connection()->beforeExecuting(function (string $sql) use (&$killed, $sqlStart, $connectionId) {
            if (! $killed && str_starts_with($sql, $sqlStart)) {
                $killed = true;
                DB::connection('killer')->statement("KILL {$connectionId}");
            }
        });
    }

    public function test_storage_pages_load_their_records_from_the_database(): void
    {
        $item = $this->item(['item_name' => 'Outage Test Wings']);
        $freezer = $this->location('Outage Test Freezer');
        $this->assign($item, $freezer, '7')->assertSessionHas('success');

        $this->actingAs($this->staff)->get(route('storage-locations.index', ['search' => 'Outage Test']))->assertOk()->assertSee('Outage Test Freezer');
        $this->get(route('storage-locations.show', $freezer))->assertOk()->assertSee('Outage Test Wings')->assertSee('7 kg');
        $this->get(route('storage.assignments.index', ['search' => 'Outage Test']))->assertOk()->assertSee('Outage Test Wings');
    }

    public function test_storage_pages_show_a_clear_message_without_details_while_mysql_is_down_and_work_again_after(): void
    {
        $freezer = $this->location('Outage Test Freezer');
        config(['app.debug' => true]);   // even in debug mode: no technical details on storage pages

        $this->stopDatabase();

        foreach ([route('storage-locations.index'), route('storage-locations.show', $freezer), route('storage.monitoring.index')] as $url) {
            $response = $this->actingAs($this->staff)->get($url);

            $response->assertStatus(503)
                ->assertSee('Cannot connect to the MySQL database')
                ->assertSee('XAMPP Control Panel');

            foreach (['SQLSTATE', 'select', 'storage_locations', 'Connection:', ':1', config('database.connections.mysql.database'), config('database.connections.mysql.username') . '@'] as $hidden) {
                $response->assertDontSee($hidden, false);
            }
        }

        // MySQL is back: the same pages work without restarting anything
        $this->startDatabase();
        $this->actingAs($this->staff)->get(route('storage-locations.show', $freezer))->assertOk()->assertSee('Outage Test Freezer');
    }

    public function test_a_save_sent_while_mysql_is_down_is_refused_and_saves_nothing(): void
    {
        $item = $this->item();
        $freezer = $this->location('Outage Test Freezer');
        $before = $this->storageSnapshot();
        $form = ['inventory_item_id' => $item->id, 'storage_location_id' => $freezer->id, 'quantity' => '5', 'request_token' => (string) Str::uuid()];

        $this->stopDatabase();
        $this->actingAs($this->staff)->post(route('storage.assignments.store'), $form)->assertStatus(503)->assertSee('Cannot connect to the MySQL database');
        $this->startDatabase();

        $this->assertSame($before, $this->storageSnapshot());

        // Sent again once MySQL is back: saved once
        $this->actingAs($this->staff)->post(route('storage.assignments.store'), $form)->assertSessionHas('success');
        $this->assertSame('5.00', $this->stored($item, $freezer));
    }

    public function test_a_connection_lost_in_the_middle_of_an_assignment_rolls_it_back(): void
    {
        $item = $this->item();
        $freezer = $this->location('Outage Test Freezer');
        $before = $this->storageSnapshot();
        $form = ['inventory_item_id' => $item->id, 'storage_location_id' => $freezer->id, 'quantity' => '5', 'request_token' => (string) Str::uuid()];

        // The assignment row is already written when the connection dies
        $this->killConnectionBefore('insert into `storage_movements`');

        $this->actingAs($this->staff)->post(route('storage.assignments.store'), $form)
            ->assertStatus(503)
            ->assertSee('Cannot connect to the MySQL database')
            ->assertDontSee('SQLSTATE');

        // MySQL rolled the open transaction back when the session ended
        $this->startDatabase();
        $this->assertSame($before, $this->storageSnapshot());

        // Submitting the same form again works, once
        $this->actingAs($this->staff)->post(route('storage.assignments.store'), $form)->assertSessionHas('success');
        $this->actingAs($this->staff)->post(route('storage.assignments.store'), $form)->assertSessionHas('success');
        $this->assertSame('5.00', $this->stored($item, $freezer));
        $this->assertSame(1, StorageMovement::where('inventory_item_id', $item->id)->count());
    }

    // Outside a transaction Laravel reconnects and runs the statement again
    // (framework behaviour), so a page read survives a dropped connection
    public function test_a_connection_lost_while_reading_a_page_is_reconnected_automatically(): void
    {
        $freezer = $this->location('Outage Test Freezer');
        $before = DB::selectOne('SELECT CONNECTION_ID() AS id')->id;

        $this->killConnectionBefore('select * from `storage_locations` where `id`');

        $this->actingAs($this->staff)->get(route('storage-locations.show', $freezer))->assertOk()->assertSee('Outage Test Freezer');
        $this->assertNotEquals($before, DB::selectOne('SELECT CONNECTION_ID() AS id')->id, 'A new MySQL session should have been opened.');
    }

    public function test_storage_access_rules_still_apply_and_guests_cannot_reach_storage(): void
    {
        $this->get(route('storage-locations.index'))->assertRedirect(route('login'));

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('storage-locations.index'))->assertOk();
        $this->actingAs($this->staff)->get(route('storage-locations.index'))->assertOk();
    }
}
