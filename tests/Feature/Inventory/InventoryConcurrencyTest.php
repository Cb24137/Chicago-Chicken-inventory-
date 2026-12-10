<?php

namespace Tests\Feature\Inventory;

use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\StorageAssignment;
use App\Models\StorageLocation;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\CreatesPurchaseOrders;
use Tests\Concerns\EditsInventoryItems;
use Tests\TestCase;

/**
 * C8: an inventory edit saved at the same moment as another request that
 * changes the same item (receiving stock, another edit, a storage
 * assignment).
 *
 * As in PurchaseOrderConcurrencyTest (D3), the test's own request is paused
 * at an exact point and a second real request is sent from a separate PHP
 * process (tests/Support/concurrent-request.php) with its own database
 * session:
 *
 * - "before it locks or writes the item": the second request runs to the
 *   end and commits first;
 * - "before it writes the item": the second request is started and the test
 *   waits until it is blocked by the paused request's row lock (seen in
 *   information_schema.PROCESSLIST), then lets the paused request commit.
 *
 * Received stock is never overwritten, and an item's stock is never left
 * lower than what is assigned to storage.
 *
 * The other session only sees committed rows, so this class does not use
 * RefreshDatabase. It rebuilds the test database before and after every
 * test. Runs only on chicago_chicken_inventory_test.
 */
class InventoryConcurrencyTest extends TestCase
{
    use CreatesPurchaseOrders;
    use EditsInventoryItems;

    private User $staff;
    private User $otherStaff;
    private InventoryItem $chicken;
    private StorageLocation $freezer;

    // What the second (concurrent) request returned
    private array $other = [];

    // The second request while it runs in the background
    private ?array $running = null;

    // Whether the second request had to wait for the paused request's lock
    private bool $otherWaited = false;

    protected function setUp(): void
    {
        parent::setUp();   // TestCase refuses any database not ending in _test

        $this->rebuildTestDatabase();

        $this->staff = User::factory()->create(['role' => 'staff', 'name' => 'Staff Sam']);
        $this->otherStaff = User::factory()->create(['role' => 'staff', 'name' => 'Staff Tina']);
        $this->chicken = InventoryItem::create([
            'item_name' => 'Chicken breast', 'category' => 'Food', 'unit' => 'kg',
            'quantity' => 5, 'minimum_stock' => 1, 'unit_price' => 8.50,
        ]);
        $this->freezer = StorageLocation::create(['name' => 'Freezer A', 'type' => 'Freezer', 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        // Never leave a background request behind
        if ($this->running !== null) {
            $this->finishOtherRequest();
        }

        // Leave an empty test database behind for the RefreshDatabase tests.
        // A pause point that never fired (the test failed before its request
        // got there) must not fire during the rebuild: that would stop
        // migrate:fresh part-way and leave an old schema for later classes.
        // So rebuild on a fresh connection, without the pause hook.
        if ($this->app) {
            DB::purge();
            $this->rebuildTestDatabase();
        }

        parent::tearDown();
    }

    // ----- Receiving stock while an edit is saved -----

    public function test_a_receive_that_commits_while_an_old_form_is_saved_keeps_the_received_stock(): void
    {
        $order = $this->order();
        $form = $this->actingAs($this->staff)->openInventoryEditForm($this->chicken);

        $this->beforeItLocksOrWritesTheItem(fn () => $this->otherRequest('PATCH', route('purchases.receive', $order, false), $this->otherStaff));

        $this->put(route('inventory.update', $this->chicken->id), ['unit_price' => '9.00'] + $form)
            ->assertRedirect(route('inventory.index'))
            ->assertSessionHas('success', 'Inventory item updated successfully!');

        $this->assertStringContainsString('Stock added: 20 kg Chicken breast.', (string) $this->other['success']);

        $chicken = $this->chicken->fresh();
        $this->assertSame(['25.00', '9.00'], [$chicken->quantity, $chicken->unit_price]);
    }

    public function test_a_quantity_change_is_refused_when_a_receive_commits_while_the_form_is_saved(): void
    {
        $order = $this->order();
        $form = $this->actingAs($this->staff)->openInventoryEditForm($this->chicken);

        $this->beforeItLocksOrWritesTheItem(fn () => $this->otherRequest('PATCH', route('purchases.receive', $order, false), $this->otherStaff));

        $this->put(route('inventory.update', $this->chicken->id), ['quantity' => '7', 'unit_price' => '9.00'] + $form)
            ->assertRedirect(route('inventory.edit', $this->chicken->id))
            ->assertSessionHas('error', fn (string $message) => str_contains($message, 'The stock quantity is now 25 kg (it was 5 kg when you opened the form).'));

        $chicken = $this->chicken->fresh();
        $this->assertSame(['25.00', '8.50'], [$chicken->quantity, $chicken->unit_price]);
        $this->assertNotNull($order->fresh()->stock_added_at);
    }

    // Behaviour kept from before C8: an edit holding the item's lock is
    // saved first, then the waiting receive adds its stock to it
    public function test_a_receive_sent_while_an_edit_holds_the_item_waits_and_adds_to_the_edited_quantity(): void
    {
        $order = $this->order();
        $form = $this->actingAs($this->staff)->openInventoryEditForm($this->chicken);

        $this->beforeItWritesTheItem(fn () => $this->startOtherRequest('PATCH', route('purchases.receive', $order, false), $this->otherStaff));

        $this->put(route('inventory.update', $this->chicken->id), ['quantity' => '7'] + $form)
            ->assertRedirect(route('inventory.index'));

        $this->finishOtherRequest();
        $this->assertStringContainsString('Stock added: 20 kg Chicken breast.', (string) $this->other['success']);
        $this->assertTrue($this->otherWaited, 'The receive should wait for the lock held by the edit.');

        $this->assertSame('27.00', $this->chicken->fresh()->quantity);
    }

    // ----- Two staff members -----

    public function test_another_staff_members_save_that_commits_first_keeps_both_changes(): void
    {
        $samsForm = $this->actingAs($this->staff)->openInventoryEditForm($this->chicken);
        $tinasSave = ['unit_price' => '9.00'] + $this->inventoryEditForm($this->chicken);

        $this->beforeItLocksOrWritesTheItem(fn () => $this->otherRequest('PUT', route('inventory.update', $this->chicken->id, false), $this->otherStaff, $tinasSave));

        $this->put(route('inventory.update', $this->chicken->id), ['minimum_stock' => '3'] + $samsForm)
            ->assertRedirect(route('inventory.index'));

        $this->assertSame('Inventory item updated successfully!', $this->other['success']);

        $chicken = $this->chicken->fresh();
        $this->assertSame(['9.00', '3.00', '5.00'], [$chicken->unit_price, $chicken->minimum_stock, $chicken->quantity]);
    }

    public function test_the_same_field_saved_first_by_another_staff_member_refuses_the_later_save(): void
    {
        $samsForm = $this->actingAs($this->staff)->openInventoryEditForm($this->chicken);
        $tinasSave = ['unit_price' => '9.00'] + $this->inventoryEditForm($this->chicken);

        $this->beforeItLocksOrWritesTheItem(fn () => $this->otherRequest('PUT', route('inventory.update', $this->chicken->id, false), $this->otherStaff, $tinasSave));

        $this->put(route('inventory.update', $this->chicken->id), ['unit_price' => '10.00'] + $samsForm)
            ->assertRedirect(route('inventory.edit', $this->chicken->id))
            ->assertSessionHas('error', fn (string $message) => str_contains($message, 'The unit price is now RM 9.00 (it was RM 8.50 when you opened the form).'));

        $this->assertSame('9.00', $this->chicken->fresh()->unit_price);
    }

    // ----- Storage assignments (behaviour kept from before C8) -----

    public function test_a_storage_assignment_sent_while_an_edit_lowers_the_stock_waits_and_is_refused(): void
    {
        $this->setStock(25);
        $form = $this->actingAs($this->staff)->openInventoryEditForm($this->chicken);

        $this->beforeItWritesTheItem(fn () => $this->startOtherRequest('POST', route('storage.assignments.store', [], false), $this->otherStaff, $this->assignment('20')));

        $this->put(route('inventory.update', $this->chicken->id), ['quantity' => '10'] + $form)
            ->assertRedirect(route('inventory.index'));

        $this->finishOtherRequest();
        $this->assertTrue($this->otherWaited, 'The assignment should wait for the lock held by the edit.');
        $this->assertStringContainsString('Only 10 kg of Chicken breast is unassigned', implode(' ', $this->other['errors'] ?? []));

        $this->assertSame('10.00', $this->chicken->fresh()->quantity);
        $this->assertSame(0, StorageAssignment::count());
    }

    public function test_a_storage_assignment_that_commits_first_stops_an_edit_lowering_the_stock_below_it(): void
    {
        $this->setStock(25);
        $form = $this->actingAs($this->staff)->openInventoryEditForm($this->chicken);

        $this->beforeItLocksOrWritesTheItem(fn () => $this->otherRequest('POST', route('storage.assignments.store', [], false), $this->otherStaff, $this->assignment('20')));

        $this->put(route('inventory.update', $this->chicken->id), ['quantity' => '10'] + $form)
            ->assertSessionHasErrors('quantity');
        $this->assertStringContainsString('20 kg of this item is assigned to storage locations, so the stock cannot be lower than that.', session('errors')->first('quantity'));

        $this->assertSame(302, $this->other['status']);
        $this->assertSame('25.00', $this->chicken->fresh()->quantity);
        $this->assertSame('20.00', StorageAssignment::sole()->quantity);
    }

    // ----- Helpers -----

    // 20 kg of chicken breast, approved by the supplier and ordered
    private function order(): Purchase
    {
        return $this->orderWithItem([
            'supplier_id' => Supplier::create(['name' => 'Fresh Farm', 'email' => 'orders@freshfarm.test'])->id,
            'inventory_item_id' => $this->chicken->id,
            'item_name' => 'Chicken breast',
            'quantity' => 20,
            'unit' => 'kg',
            'unit_price' => 8.50,
            'total_cost' => 170,
            'status' => 'ordered',
            'approval_status' => 'approved',
        ]);
    }

    private function setStock(float $quantity): void
    {
        InventoryItem::whereKey($this->chicken->id)->update(['quantity' => $quantity]);
    }

    private function assignment(string $quantity): array
    {
        return [
            'inventory_item_id' => $this->chicken->id,
            'storage_location_id' => $this->freezer->id,
            'quantity' => $quantity,
            'request_token' => (string) Str::uuid(),
        ];
    }

    // Pause the test's request just before its first statement that locks
    // (SELECT ... FOR UPDATE) or writes the inventory item, and run
    // $concurrent once
    private function beforeItLocksOrWritesTheItem(callable $concurrent): void
    {
        $this->beforeItemStatement(true, $concurrent);
    }

    // Pause the test's request just before its first statement that writes
    // the inventory item (after any lock it takes), and run $concurrent once
    private function beforeItWritesTheItem(callable $concurrent): void
    {
        $this->beforeItemStatement(false, $concurrent);
    }

    private function beforeItemStatement(bool $orLock, callable $concurrent): void
    {
        $fired = false;

        DB::connection()->beforeExecuting(function (string $sql) use (&$fired, $orLock, $concurrent) {
            $item = str_contains($sql, '`inventory_items`');
            $write = preg_match('/^\s*(insert|update|delete)\b/i', $sql) === 1;
            $lock = preg_match('/\bfor update\s*$/i', $sql) === 1;

            if (! $fired && $item && ($write || ($orLock && $lock))) {
                $fired = true;
                $concurrent();
            }
        });
    }

    // Send a request from a separate PHP process and wait until it has
    // finished and committed
    private function otherRequest(string $method, string $path, User $as, array $params = []): void
    {
        $this->startOtherRequest($method, $path, $as, $params, false);
        $this->finishOtherRequest();
    }

    // Start a request in a separate PHP process. Unless told not to, wait
    // until it has either finished or is blocked by a lock this test's
    // database session holds; the test's request then carries on.
    private function startOtherRequest(string $method, string $path, User $as, array $params = [], bool $untilBlockedOrDone = true): void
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
        ]);

        $out = tempnam(sys_get_temp_dir(), 'ccc-race-out');
        $err = tempnam(sys_get_temp_dir(), 'ccc-race-err');

        $process = proc_open(
            [PHP_BINARY, base_path('tests/Support/concurrent-request.php'), $method, $path, (string) $as->id, json_encode($params)],
            [1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']],
            $pipes,
            base_path(),
            $env
        );

        $this->running = ['process' => $process, 'out' => $out, 'err' => $err, 'exit' => null];
        $this->otherWaited = false;

        if (! $untilBlockedOrDone) {
            return;
        }

        $deadline = microtime(true) + 30;

        while (microtime(true) < $deadline) {
            $status = proc_get_status($process);

            if (! $status['running']) {
                $this->running['exit'] = $status['exitcode'];

                return;
            }

            // Another session on this database that has been inside one
            // statement on the inventory item for over 250 ms: a key lookup
            // that is not blocked takes well under a millisecond. (MariaDB
            // 10.4 does not list this wait in INNODB_LOCK_WAITS.)
            $blockedByUs = DB::selectOne(
                "SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST
                 WHERE ID <> CONNECTION_ID() AND DB = DATABASE()
                   AND COMMAND IN ('Query', 'Execute') AND TIME_MS > 250
                   AND INFO LIKE '%`inventory_items`%'"
            )->waiting;

            if ($blockedByUs > 0) {
                $this->otherWaited = true;

                return;
            }

            usleep(20000);
        }

        throw new RuntimeException('The concurrent request neither finished nor waited for a lock within 30 seconds.');
    }

    private function finishOtherRequest(): void
    {
        ['process' => $process, 'out' => $out, 'err' => $err, 'exit' => $exitCode] = $this->running;
        $this->running = null;

        try {
            $closed = proc_close($process);
            $exitCode ??= $closed;
            $result = json_decode((string) file_get_contents($out), true);

            if ($exitCode !== 0 || ! is_array($result)) {
                throw new RuntimeException("The concurrent request failed (exit {$exitCode}): " . file_get_contents($err) . file_get_contents($out));
            }
        } finally {
            @unlink($out);
            @unlink($err);
        }

        // It really was another database session
        $this->assertNotEquals(DB::selectOne('SELECT CONNECTION_ID() AS id')->id, $result['connection_id']);

        $this->other = $result;
    }

    private function rebuildTestDatabase(): void
    {
        $database = DB::connection()->getDatabaseName();

        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException("Refusing to rebuild \"{$database}\".");
        }

        Artisan::call('migrate:fresh');
    }
}
