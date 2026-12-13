<?php

namespace Tests\Feature\Storage;

use App\Models\InventoryItem;
use App\Models\StorageAssignment;
use App\Models\StorageLocation;
use App\Models\StorageMovement;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Module 3 reliability, scenario 4.3.2 (duplicate assignment) and tactic 9
 * (idempotency), with real concurrent requests.
 *
 * Each request runs through the full HTTP stack in its own PHP process
 * (tests/Support/concurrent-request.php), so it has its own MySQL session,
 * exactly like two browsers. Two ways of making them overlap:
 *  - simultaneous: both processes wait for the same agreed moment and then
 *    send their request;
 *  - forced: the test's own request is paused while it holds the item's lock,
 *    a second request is started and the test waits until MySQL shows it
 *    blocked by that lock (information_schema.PROCESSLIST), then lets the
 *    first one commit.
 *
 * The other sessions only see committed rows, so this class does not use
 * RefreshDatabase. It uses the test database only, records the highest id
 * of each table first and deletes every row it added afterwards.
 */
class StorageConcurrencyTest extends TestCase
{
    private const TABLES = ['activity_logs', 'notifications', 'storage_movements', 'storage_assignments', 'storage_locations', 'inventory_items', 'users'];

    private User $staff;
    private User $otherStaff;
    private InventoryItem $chicken;
    private StorageLocation $freezer;
    private array $highestIds = [];

    // The second request while it runs in the background
    private ?array $running = null;

    protected function setUp(): void
    {
        parent::setUp();   // refuses any database not ending in _test

        if (! Schema::hasTable('storage_movements')) {
            Artisan::call('migrate');
        }

        foreach (self::TABLES as $table) {
            $this->highestIds[$table] = DB::table($table)->max('id') ?? 0;
        }

        $this->staff = User::factory()->create(['role' => 'staff', 'name' => 'Staff Sam']);
        $this->otherStaff = User::factory()->create(['role' => 'staff', 'name' => 'Staff Tina']);
        $this->chicken = InventoryItem::create([
            'item_name' => 'Race Test Chicken', 'category' => 'Food', 'unit' => 'kg',
            'quantity' => 10, 'minimum_stock' => 1, 'unit_price' => 8.50,
        ]);
        $this->freezer = StorageLocation::create(['name' => 'Race Test Freezer', 'type' => 'Freezer', 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        if ($this->running !== null) {
            $this->finish($this->running);
            $this->running = null;
        }

        DB::purge();
        $database = DB::connection()->getDatabaseName();
        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException("Refusing to clean up \"{$database}\".");
        }

        foreach (self::TABLES as $table) {
            DB::table($table)->where('id', '>', $this->highestIds[$table])->delete();
        }

        parent::tearDown();
    }

    private function assignment(string $quantity, ?string $token = null, ?StorageLocation $location = null): array
    {
        return [
            'inventory_item_id' => $this->chicken->id,
            'storage_location_id' => ($location ?? $this->freezer)->id,
            'quantity' => $quantity,
            'request_token' => $token ?? (string) Str::uuid(),
        ];
    }

    private function storePath(): string
    {
        return route('storage.assignments.store', [], false);
    }

    // ---------- Same form submitted twice (double click, two tabs, resend) ----------

    public function test_the_same_form_sent_twice_at_the_same_moment_is_assigned_once(): void
    {
        $form = $this->assignment('4');

        [$first, $second] = $this->simultaneously([
            ['POST', $this->storePath(), $this->staff, $form],
            ['POST', $this->storePath(), $this->staff, $form],
        ]);

        // Both get a success page (the second shows the first one's result)
        $this->assertSame([302, 302], [$first['status'], $second['status']]);
        $this->assertNotNull($first['success']);
        $this->assertNotNull($second['success']);

        $this->assertSame(['4.00'], StorageAssignment::where('inventory_item_id', $this->chicken->id)->pluck('quantity')->all());
        $this->assertSame(1, StorageMovement::where('request_token', $form['request_token'])->count());
        $this->assertSame(1, DB::table('activity_logs')->where('module', 'storage')->where('action', 'assigned')->where('id', '>', $this->highestIds['activity_logs'])->count());
        $this->assertSame('10.00', $this->chicken->fresh()->quantity, 'Module 1 stock is never changed by storage.');
    }

    public function test_a_resent_form_that_arrives_while_the_first_holds_the_lock_waits_and_does_not_assign_again(): void
    {
        $form = $this->assignment('4');

        $this->whileHoldingTheItemLock(fn () => $this->startBlocked('POST', $this->storePath(), $this->staff, $form));

        $this->actingAs($this->staff)->post(route('storage.assignments.store'), $form)->assertSessionHas('success');

        $other = $this->finish($this->running);
        $this->running = null;
        $this->assertTrue($other['waited'], 'The second request should have waited for the first one\'s lock.');
        $this->assertSame(302, $other['status']);
        $this->assertNotNull($other['success']);

        $this->assertSame(['4.00'], StorageAssignment::where('inventory_item_id', $this->chicken->id)->pluck('quantity')->all());
        $this->assertSame(1, StorageMovement::where('request_token', $form['request_token'])->count());
    }

    // ---------- Two different forms for the same item and location ----------

    public function test_two_staff_assigning_the_same_item_to_the_same_location_at_once_create_one_assignment(): void
    {
        [$first, $second] = $this->simultaneously([
            ['POST', $this->storePath(), $this->staff, $this->assignment('4')],
            ['POST', $this->storePath(), $this->otherStaff, $this->assignment('4')],
        ]);

        $errors = implode(' ', [...($first['errors'] ?? []), ...($second['errors'] ?? [])]);

        $this->assertSame(1, count(array_filter([$first['success'], $second['success']])), 'Exactly one may succeed.');
        $this->assertStringContainsString('Race Test Freezer already holds 4 kg of Race Test Chicken', $errors);
        $this->assertSame(['4.00'], StorageAssignment::where('inventory_item_id', $this->chicken->id)->pluck('quantity')->all());
        $this->assertNoServerError($first);
        $this->assertNoServerError($second);
    }

    public function test_a_second_assignment_waiting_for_the_lock_is_refused_once_the_first_commits(): void
    {
        $this->whileHoldingTheItemLock(fn () => $this->startBlocked('POST', $this->storePath(), $this->otherStaff, $this->assignment('4')));

        $this->actingAs($this->staff)->post(route('storage.assignments.store'), $this->assignment('4'))->assertSessionHas('success');

        $other = $this->finish($this->running);
        $this->running = null;
        $this->assertTrue($other['waited']);
        $this->assertStringContainsString('already holds 4 kg', implode(' ', $other['errors'] ?? []));
        $this->assertSame(['4.00'], StorageAssignment::where('inventory_item_id', $this->chicken->id)->pluck('quantity')->all());
    }

    public function test_simultaneous_assignments_to_different_locations_never_exceed_the_stock(): void
    {
        $chiller = StorageLocation::create(['name' => 'Race Test Chiller', 'type' => 'Refrigerator', 'is_active' => true]);

        // 10 kg in stock; 6 kg to each location would be 12 kg
        [$first, $second] = $this->simultaneously([
            ['POST', $this->storePath(), $this->staff, $this->assignment('6')],
            ['POST', $this->storePath(), $this->otherStaff, $this->assignment('6', null, $chiller)],
        ]);

        $this->assertSame(1, count(array_filter([$first['success'], $second['success']])));
        $this->assertStringContainsString('Only 4 kg of Race Test Chicken is unassigned', implode(' ', [...($first['errors'] ?? []), ...($second['errors'] ?? [])]));
        $this->assertSame('6.00', number_format((float) StorageAssignment::where('inventory_item_id', $this->chicken->id)->sum('quantity'), 2, '.', ''));
    }

    public function test_two_new_locations_with_the_same_name_at_once_create_one_and_explain_the_other(): void
    {
        $form = ['name' => 'Race Test Dry Store', 'type' => 'Dry Storage', 'is_active' => '1'];

        [$first, $second] = $this->simultaneously([
            ['POST', route('storage-locations.store', [], false), $this->staff, $form],
            ['POST', route('storage-locations.store', [], false), $this->otherStaff, $form],
        ]);

        $this->assertSame(1, StorageLocation::where('name', 'Race Test Dry Store')->count());
        $this->assertSame(1, count(array_filter([$first['success'], $second['success']])));
        $this->assertContains('Another storage location already uses this name.', [...($first['errors'] ?? []), ...($second['errors'] ?? [])]);
        $this->assertNoServerError($first);
        $this->assertNoServerError($second);
    }

    // ---------- Helpers ----------

    // A refused request answers with a form message (a handled validation
    // exception), never with a server error
    private function assertNoServerError(array $result): void
    {
        $this->assertLessThan(500, $result['status']);
        $this->assertTrue($result['exception'] === null || str_starts_with($result['exception'], 'Illuminate\Validation\ValidationException'), (string) $result['exception']);
    }

    // Pause the test's request just after it has locked the inventory item
    // (its first write after the lock), run $concurrent once
    private function whileHoldingTheItemLock(callable $concurrent): void
    {
        $fired = false;
        $locked = false;

        DB::connection()->beforeExecuting(function (string $sql) use (&$fired, &$locked, $concurrent) {
            if (str_contains($sql, '`inventory_items`') && preg_match('/\bfor update\s*$/i', $sql)) {
                $locked = true;

                return;
            }

            if ($locked && ! $fired && preg_match('/^\s*(insert|update|delete)\b/i', $sql)) {
                $fired = true;
                $concurrent();
            }
        });
    }

    // Start the requests in separate processes, have them send at the same
    // moment, and wait for both
    private function simultaneously(array $requests): array
    {
        $startAt = microtime(true) + 2.0;   // time for both processes to boot
        $running = array_map(fn ($request) => $this->start(...$request, startAt: $startAt), $requests);

        return array_map(fn ($process) => $this->finish($process), $running);
    }

    // Start one request and return once it is blocked by this session's lock
    // (or has finished)
    private function startBlocked(string $method, string $path, User $as, array $params): void
    {
        $this->running = $this->start($method, $path, $as, $params);
        $deadline = microtime(true) + 30;

        while (microtime(true) < $deadline) {
            if (! proc_get_status($this->running['process'])['running']) {
                return;
            }

            // Another session on this database inside one statement on the
            // inventory item for over 250 ms: waiting for our lock
            $waiting = DB::selectOne(
                "SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST
                 WHERE ID <> CONNECTION_ID() AND DB = DATABASE()
                   AND COMMAND IN ('Query', 'Execute') AND TIME_MS > 250
                   AND INFO LIKE '%`inventory_items`%'"
            )->waiting;

            if ($waiting > 0) {
                $this->running['waited'] = true;

                return;
            }

            usleep(20000);
        }

        throw new RuntimeException('The concurrent request neither finished nor waited for a lock within 30 seconds.');
    }

    private function start(string $method, string $path, User $as, array $params, ?float $startAt = null): array
    {
        $database = DB::connection()->getDatabaseName();
        $this->assertStringEndsWith('_test', $database);

        $env = array_merge(getenv(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => $database,
            'SESSION_DRIVER' => 'array',
            'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
            'BCRYPT_ROUNDS' => '4',
            'LOG_CHANNEL' => 'null',
            'CONCURRENT_START_AT' => $startAt ? sprintf('%.6F', $startAt) : '',
        ]);

        $out = tempnam(sys_get_temp_dir(), 'ccc-m3-out');
        $err = tempnam(sys_get_temp_dir(), 'ccc-m3-err');

        $process = proc_open(
            [PHP_BINARY, base_path('tests/Support/concurrent-request.php'), $method, $path, (string) $as->id, json_encode($params)],
            [1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']],
            $pipes,
            base_path(),
            $env
        );

        return ['process' => $process, 'out' => $out, 'err' => $err, 'waited' => false];
    }

    private function finish(array $running): array
    {
        try {
            $exitCode = proc_close($running['process']);
            $result = json_decode((string) file_get_contents($running['out']), true);

            if ($exitCode !== 0 || ! is_array($result)) {
                throw new RuntimeException("The concurrent request failed (exit {$exitCode}): " . file_get_contents($running['err']) . file_get_contents($running['out']));
            }
        } finally {
            @unlink($running['out']);
            @unlink($running['err']);
        }

        // It really was another database session
        $this->assertNotEquals(DB::selectOne('SELECT CONNECTION_ID() AS id')->id, $result['connection_id']);

        return $result + ['waited' => $running['waited']];
    }
}
