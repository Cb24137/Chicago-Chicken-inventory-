<?php

namespace Tests\Feature\Purchasing;

use App\Models\ActivityLog;
use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\Concerns\CreatesPurchaseOrders;
use Tests\Concerns\ReadsOrderVersions;
use Tests\TestCase;

/**
 * D3: purchase-order requests that run at the same time.
 *
 * Each test pauses one real request (sent by the test) at an exact point and,
 * while it is paused, sends a second real request from a separate PHP process
 * (tests/Support/concurrent-request.php) with its own database session:
 *
 * - "before it locks or writes the order": the second request runs to the
 *   end and commits first; the paused request must then notice the change.
 * - "before it writes the order": the second request is started and the test
 *   waits until it has either finished or is blocked by the paused request's
 *   row lock (seen in information_schema.PROCESSLIST); the paused
 *   request then commits, and the second request must see its result.
 *
 * The pause points do not depend on how the controller is written, so the
 * same tests showed the defects in the code before the D3 fix (evidence in
 * the D3 checkpoints) and pass with the fix. The order is never left
 * cancelled or deleted with stock added, and its items never change after
 * the supplier approved them or after stock was added.
 *
 * The other session can only see committed rows, so this class does not use
 * RefreshDatabase (which keeps each test inside one uncommitted
 * transaction). It rebuilds the test database before and after every test.
 * Runs only on chicago_chicken_inventory_test.
 */
class PurchaseOrderConcurrencyTest extends TestCase
{
    use CreatesPurchaseOrders;
    use ReadsOrderVersions;

    private User $staff;
    private User $otherStaff;
    private Supplier $supplier;
    private User $supplierUser;
    private InventoryItem $chicken;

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
        $this->supplier = Supplier::create(['name' => 'Fresh Farm', 'email' => 'orders@freshfarm.test']);
        $this->supplierUser = $this->supplierPortalAccount($this->supplier);
        $this->chicken = InventoryItem::create([
            'item_name' => 'Chicken breast', 'category' => 'Food', 'unit' => 'kg',
            'quantity' => 5, 'minimum_stock' => 1, 'unit_price' => 8.50,
        ]);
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
        // So rebuild on a fresh connection, with the pause listeners removed.
        if ($this->app) {
            Event::forget(TransactionBeginning::class);
            DB::purge();
            $this->rebuildTestDatabase();
        }

        parent::tearDown();
    }

    // ----- C1: receive vs cancel -----

    public function test_a_receive_that_commits_first_stops_a_cancel(): void
    {
        $order = $this->order();

        $this->beforeItLocksOrWritesTheOrder(fn () => $this->otherRequest('PATCH', route('purchases.receive', $order, false), $this->otherStaff));

        $this->actingAs($this->staff)
            ->patch(route('purchases.cancel', $order))
            ->assertSessionHas('error', "{$order->po_number} is already Received, so it cannot be cancelled.");

        $this->assertStringContainsString('marked as received. Stock added: 10 kg Chicken breast.', (string) $this->other['success']);

        $order->refresh();
        $this->assertSame('received', $order->status);
        $this->assertNotNull($order->stock_added_at);
        $this->assertEquals(15, (float) $this->chicken->fresh()->quantity);
    }

    public function test_a_receive_sent_while_a_cancel_holds_the_order_waits_and_is_refused(): void
    {
        $order = $this->order();

        $this->beforeItWritesTheOrder(fn () => $this->startOtherRequest('PATCH', route('purchases.receive', $order, false), $this->otherStaff));

        $this->actingAs($this->staff)
            ->patch(route('purchases.cancel', $order))
            ->assertSessionHas('success', "Purchase order {$order->po_number} cancelled.");

        $this->finishOtherRequest();
        $this->assertSame("{$order->po_number} is cancelled, so it cannot be received.", $this->other['error']);

        $order->refresh();
        $this->assertSame('cancelled', $order->status);
        $this->assertNull($order->stock_added_at);
        $this->assertEquals(5, (float) $this->chicken->fresh()->quantity);
        $this->assertTrue($this->otherWaited, 'The receive should wait for the lock held by the cancel.');
    }

    // ----- C2: receive vs delete -----

    public function test_a_receive_that_commits_first_stops_a_delete(): void
    {
        $order = $this->order();

        $this->beforeItLocksOrWritesTheOrder(fn () => $this->otherRequest('PATCH', route('purchases.receive', $order, false), $this->otherStaff));

        $this->actingAs($this->staff)
            ->delete(route('purchases.destroy', $order))
            ->assertSessionHas('error', "{$order->po_number} has already added stock to inventory, so it is kept as a stock record and cannot be deleted.");

        $this->assertStringContainsString('marked as received', (string) $this->other['success']);
        $this->assertSame('received', $order->fresh()->status);
        $this->assertDatabaseHas('purchase_items', ['purchase_id' => $order->id]);
        $this->assertEquals(15, (float) $this->chicken->fresh()->quantity);
    }

    public function test_a_receive_sent_while_a_delete_holds_the_order_finds_no_order(): void
    {
        $order = $this->order();
        $number = $order->po_number;

        $this->beforeItWritesTheOrder(fn () => $this->startOtherRequest('PATCH', route('purchases.receive', $order, false), $this->otherStaff));

        $this->actingAs($this->staff)
            ->delete(route('purchases.destroy', $order))
            ->assertSessionHas('success', "Purchase order {$number} deleted successfully!");

        $this->finishOtherRequest();
        $this->assertSame(404, $this->other['status']);

        $this->assertDatabaseMissing('purchases', ['id' => $order->id]);
        $this->assertEquals(5, (float) $this->chicken->fresh()->quantity);
        $this->assertFalse(ActivityLog::where('action', 'received')->exists());
        $this->assertTrue(ActivityLog::where('action', 'deleted')->where('description', 'like', "%{$number}%")->exists());
        $this->assertTrue($this->otherWaited, 'The receive should wait for the lock held by the delete.');
    }

    // Delete before receive: the receive finds the order gone (as when the
    // order is missing before the request starts)
    public function test_a_delete_that_commits_first_stops_a_receive(): void
    {
        $order = $this->order();

        $this->beforeItLocksOrWritesTheOrder(fn () => $this->otherRequest('DELETE', route('purchases.destroy', $order, false), $this->otherStaff));

        $this->actingAs($this->staff)
            ->patch(route('purchases.receive', $order))
            ->assertNotFound();

        $this->assertStringContainsString('deleted successfully', (string) $this->other['success']);
        $this->assertDatabaseMissing('purchases', ['id' => $order->id]);
        $this->assertEquals(5, (float) $this->chicken->fresh()->quantity);
    }

    // ----- C3: supplier approval vs edit -----

    public function test_an_edit_is_refused_when_the_supplier_approved_after_the_form_was_checked(): void
    {
        $order = $this->order(['status' => 'pending', 'approval_status' => 'pending']);
        $line = $order->items->sole();

        // Both pages were opened before either request (C5/C6 versions)
        $supplierVersion = $this->supplierPageVersion($order, $this->supplierUser);
        $formVersion = $this->editFormVersion($order, $this->staff);

        $this->beforeItLocksOrWritesTheOrder(fn () => $this->otherRequest('PATCH', route('supplier.orders.approve', $order, false), $this->supplierUser, ['version' => $supplierVersion]));

        $this->actingAs($this->staff)
            ->put(route('purchases.update', $order), [
                'version' => $formVersion,
                'supplier_id' => $this->supplier->id,
                'notes' => 'Please deliver before noon',
                'items' => [['id' => $line->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '20']],
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('purchases.show', $order))
            ->assertSessionHas('error', $this->staleEditMessage($order));

        $this->assertStringContainsString('approved', (string) $this->other['success']);

        // The supplier's approval stands, for exactly what they approved
        $order->refresh()->load('items');
        $this->assertSame('approved', $order->approval_status);
        $this->assertSame('10.00', $order->items->sole()->quantity);
        $this->assertSame($line->id, $order->items->sole()->id);
        $this->assertSame('85.00', $order->total_cost);
        $this->assertNull($order->notes);

        // ...and the supplier is not told an approved order is "waiting for your response"
        $this->assertFalse($this->supplierUser->notifications()->where('data', 'like', '%was updated%')->exists());
        // Compared with the name the activity log stores for orders (their
        // morph class), so the check keeps its meaning if the model moves
        $this->assertFalse(ActivityLog::where('action', 'updated')->where('subject_type', (new Purchase)->getMorphClass())->exists());
    }

    // The supplier's answer is never lost by an edit of a waiting order
    // either: cancelling it while it is edited also refuses the stale edit
    public function test_an_edit_is_refused_when_a_waiting_order_was_cancelled_after_the_form_was_checked(): void
    {
        $order = $this->order(['status' => 'pending', 'approval_status' => 'pending']);
        $line = $order->items->sole();

        $formVersion = $this->editFormVersion($order, $this->staff);

        $this->beforeItLocksOrWritesTheOrder(fn () => $this->otherRequest('PATCH', route('purchases.cancel', $order, false), $this->otherStaff));

        $this->actingAs($this->staff)
            ->put(route('purchases.update', $order), [
                'version' => $formVersion,
                'supplier_id' => $this->supplier->id,
                'items' => [['id' => $line->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '20']],
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('error', $this->staleEditMessage($order));

        $order->refresh()->load('items');
        $this->assertSame('cancelled', $order->status);
        $this->assertSame('10.00', $order->items->sole()->quantity);
        $this->assertSame('85.00', $order->total_cost);
        $this->assertFalse($this->supplierUser->notifications()->where('data', 'like', '%was updated%')->exists());
    }

    // ----- C4: receive vs edit of an order from before supplier approval -----

    public function test_an_edit_of_an_older_order_is_refused_when_it_was_received_after_the_form_was_checked(): void
    {
        $order = $this->order(['approval_status' => null]);
        $line = $order->items->sole();

        $formVersion = $this->editFormVersion($order, $this->staff);

        $this->beforeItLocksOrWritesTheOrder(fn () => $this->otherRequest('PATCH', route('purchases.receive', $order, false), $this->otherStaff));

        $this->actingAs($this->staff)
            ->put(route('purchases.update', $order), [
                'version' => $formVersion,
                'supplier_id' => $this->supplier->id,
                'items' => [['id' => $line->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '20']],
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('error', $this->staleEditMessage($order));

        $order->refresh()->load('items');
        $this->assertSame('received', $order->status);
        $this->assertEquals(15, (float) $this->chicken->fresh()->quantity);
        $this->assertSame('10.00', $order->items->sole()->quantity);
        $this->assertSame('10.00', $order->items->sole()->stock_added_quantity);
        $this->assertSame('85.00', $order->total_cost);
    }

    public function test_a_receive_sent_while_an_edit_of_an_older_order_holds_it_adds_the_edited_quantity(): void
    {
        $order = $this->order(['approval_status' => null]);
        $line = $order->items->sole();

        $formVersion = $this->editFormVersion($order, $this->staff);

        $this->beforeItWritesTheOrder(fn () => $this->startOtherRequest('PATCH', route('purchases.receive', $order, false), $this->otherStaff));

        $this->actingAs($this->staff)
            ->put(route('purchases.update', $order), [
                'version' => $formVersion,
                'supplier_id' => $this->supplier->id,
                'items' => [['id' => $line->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '20']],
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', "Purchase order {$order->po_number} updated.");

        $this->finishOtherRequest();
        $this->assertStringContainsString('Stock added: 20 kg Chicken breast.', (string) $this->other['success']);

        // What was received is exactly what the order says
        $order->refresh()->load('items');
        $this->assertSame('received', $order->status);
        $this->assertSame('20.00', $order->items->sole()->quantity);
        $this->assertSame('20.00', $order->items->sole()->stock_added_quantity);
        $this->assertSame('170.00', $order->total_cost);
        $this->assertEquals(25, (float) $this->chicken->fresh()->quantity);
        $this->assertTrue($this->otherWaited, 'The receive should wait for the lock held by the edit.');
    }

    // ----- Protected before the D3 fix too (kept as regression tests) -----

    // The second receive re-checks the locked row and adds nothing
    public function test_a_receive_that_commits_first_stops_a_second_receive_adding_stock_again(): void
    {
        $order = $this->order();

        $this->whenTransactionBegins(fn () => $this->otherRequest('PATCH', route('purchases.receive', $order, false), $this->otherStaff));

        $this->actingAs($this->staff)
            ->patch(route('purchases.receive', $order))
            ->assertSessionHas('error', "{$order->po_number} has already been received.");

        $this->assertStringContainsString('marked as received', (string) $this->other['success']);
        $this->assertEquals(15, (float) $this->chicken->fresh()->quantity);
        $this->assertSame(1, ActivityLog::where('action', 'received')->count());
    }

    // While one receive holds the order's row lock, a second session cannot
    // read the order for its own receive: it waits (here it gives up after
    // 1 second instead of MySQL's 50, which is a test setting only)
    public function test_a_receive_holds_the_order_row_lock_until_it_commits(): void
    {
        $order = $this->order();

        $this->whenPurchase('updating', fn () => $this->otherRequest('PATCH', route('purchases.receive', $order, false), $this->otherStaff, [], 1));

        $this->actingAs($this->staff)
            ->patch(route('purchases.receive', $order))
            ->assertSessionHas('success');

        $this->assertSame(500, $this->other['status']);
        $this->assertStringContainsString('Lock wait timeout exceeded', (string) $this->other['exception']);
        $this->assertEquals(15, (float) $this->chicken->fresh()->quantity);
    }

    public function test_a_cancel_that_commits_first_stops_a_receive(): void
    {
        $order = $this->order();

        $this->whenTransactionBegins(fn () => $this->otherRequest('PATCH', route('purchases.cancel', $order, false), $this->otherStaff));

        $this->actingAs($this->staff)
            ->patch(route('purchases.receive', $order))
            ->assertSessionHas('error', "{$order->po_number} is cancelled, so it cannot be received.");

        $order->refresh();
        $this->assertSame('cancelled', $order->status);
        $this->assertNull($order->stock_added_at);
        $this->assertEquals(5, (float) $this->chicken->fresh()->quantity);
    }

    public function test_a_cancel_that_commits_first_stops_marking_the_order_as_ordered(): void
    {
        $order = $this->order(['status' => 'pending']);

        $this->whenTransactionBegins(fn () => $this->otherRequest('PATCH', route('purchases.cancel', $order, false), $this->otherStaff));

        $this->actingAs($this->staff)
            ->patch(route('purchases.ordered', $order))
            ->assertSessionHas('error', "{$order->po_number} is already Cancelled.");

        $this->assertSame('cancelled', $order->fresh()->status);
    }

    public function test_a_cancel_that_commits_first_stops_the_supplier_decision(): void
    {
        $order = $this->order(['status' => 'pending', 'approval_status' => 'pending']);

        $supplierVersion = $this->supplierPageVersion($order, $this->supplierUser);

        $this->whenTransactionBegins(fn () => $this->otherRequest('PATCH', route('purchases.cancel', $order, false), $this->otherStaff));

        $this->actingAs($this->supplierUser)
            ->patch(route('supplier.orders.approve', $order), ['version' => $supplierVersion])
            ->assertSessionHas('error', "{$order->po_number} was cancelled by Chicago Chicken City, so no response is needed.");

        $order->refresh();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame('pending', $order->approval_status);
        $this->assertNull($order->approval_responded_at);
    }

    // An approved order's items are locked, so editing it while it is being
    // received only changes the notes; the receipt and the stock stay right
    public function test_editing_notes_of_an_approved_order_while_it_is_received_keeps_both(): void
    {
        $order = $this->order();

        $formVersion = $this->editFormVersion($order, $this->staff);

        $this->whenTransactionBegins(fn () => $this->otherRequest('PATCH', route('purchases.receive', $order, false), $this->otherStaff));

        $this->actingAs($this->staff)
            ->put(route('purchases.update', $order), ['version' => $formVersion, 'supplier_id' => $this->supplier->id, 'notes' => 'Deliver to the back door'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $order->refresh()->load('items');
        $this->assertSame('received', $order->status);
        $this->assertSame('Deliver to the back door', $order->notes);
        $this->assertSame('10.00', $order->items->sole()->quantity);
        $this->assertSame('10.00', $order->items->sole()->stock_added_quantity);
        $this->assertEquals(15, (float) $this->chicken->fresh()->quantity);
    }

    // ----- Helpers -----

    // 10 kg of chicken breast at RM 8.50, approved by the supplier and ordered
    private function order(array $overrides = []): Purchase
    {
        return $this->orderWithItem(array_merge([
            'supplier_id' => $this->supplier->id,
            'inventory_item_id' => $this->chicken->id,
            'item_name' => 'Chicken breast',
            'quantity' => 10,
            'unit' => 'kg',
            'unit_price' => 8.50,
            'total_cost' => 85,
            'status' => 'ordered',
            'approval_status' => 'approved',
        ], $overrides));
    }

    private function staleEditMessage(Purchase $order): string
    {
        return "Purchase order {$order->po_number} was changed by someone else while you were editing it, so your changes were not saved. "
            . 'Please check the order as it is now and edit it again if needed.';
    }

    // Pause the test's request just before its first statement that locks
    // (SELECT ... FOR UPDATE) or writes the order or its lines, and run
    // $concurrent once
    private function beforeItLocksOrWritesTheOrder(callable $concurrent): void
    {
        $this->beforeOrderStatement(true, $concurrent);
    }

    // Pause the test's request just before its first statement that writes
    // the order or its lines (after any lock it takes), and run $concurrent once
    private function beforeItWritesTheOrder(callable $concurrent): void
    {
        $this->beforeOrderStatement(false, $concurrent);
    }

    private function beforeOrderStatement(bool $orLock, callable $concurrent): void
    {
        $fired = false;

        DB::connection()->beforeExecuting(function (string $sql) use (&$fired, $orLock, $concurrent) {
            $order = str_contains($sql, '`purchases`') || str_contains($sql, '`purchase_items`');
            $write = preg_match('/^\s*(insert|update|delete)\b/i', $sql) === 1;
            $lock = preg_match('/\bfor update\s*$/i', $sql) === 1;

            if (! $fired && $order && ($write || ($orLock && $lock))) {
                $fired = true;
                $concurrent();
            }
        });
    }

    // Pause the test's request when it fires this purchase model event (just
    // before the SQL runs) and run $concurrent once
    private function whenPurchase(string $event, callable $concurrent): void
    {
        $fired = false;

        Purchase::$event(function () use (&$fired, $concurrent) {
            if (! $fired) {
                $fired = true;
                $concurrent();
            }
        });
    }

    // Pause the test's request when it opens its first database transaction
    // and run $concurrent once
    private function whenTransactionBegins(callable $concurrent): void
    {
        $fired = false;

        Event::listen(TransactionBeginning::class, function () use (&$fired, $concurrent) {
            if (! $fired) {
                $fired = true;
                $concurrent();
            }
        });
    }

    // Send a request from a separate PHP process and wait until it has
    // finished and committed
    private function otherRequest(string $method, string $path, User $as, array $params = [], int $lockWaitSeconds = 0): void
    {
        $this->startOtherRequest($method, $path, $as, $params, $lockWaitSeconds, false);
        $this->finishOtherRequest();
    }

    // Start a request in a separate PHP process. Unless told not to, wait
    // until it has either finished or is blocked by a lock this test's
    // database session holds; the test's request then carries on.
    private function startOtherRequest(string $method, string $path, User $as, array $params = [], int $lockWaitSeconds = 0, bool $untilBlockedOrDone = true): void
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
            [PHP_BINARY, base_path('tests/Support/concurrent-request.php'), $method, $path, (string) $as->id, json_encode($params), (string) $lockWaitSeconds],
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
            // statement on the order tables for over 250 ms: a key lookup
            // that is not blocked takes well under a millisecond. (MariaDB
            // 10.4 does not list this wait in INNODB_LOCK_WAITS.)
            $blockedByUs = DB::selectOne(
                "SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST
                 WHERE ID <> CONNECTION_ID() AND DB = DATABASE()
                   AND COMMAND IN ('Query', 'Execute') AND TIME_MS > 250
                   AND (INFO LIKE '%`purchases`%' OR INFO LIKE '%`purchase_items`%')"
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
