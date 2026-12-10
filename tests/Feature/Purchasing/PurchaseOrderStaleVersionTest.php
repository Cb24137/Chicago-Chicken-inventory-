<?php

namespace Tests\Feature\Purchasing;

use App\Models\ActivityLog;
use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\Concerns\CreatesPurchaseOrders;
use Tests\Concerns\ReadsOrderVersions;
use Tests\TestCase;

/**
 * C5 and C6: purchase-order changes made from a page that was opened before
 * someone else changed the order.
 *
 * C5: two staff members edit the same purchase order.
 * C6: a supplier approves or rejects an order that staff changed after the
 *     supplier's page was shown.
 *
 * Every edit form and every supplier decision carries the version of the
 * order the page showed (its supplier, notes and lines). A save or decision
 * is refused, as a whole, when the order is no longer that version; the
 * check is made on the locked order row, so it also holds when two requests
 * overlap. Stage H3 recorded the earlier behaviour (characterization tests
 * in the H3 checkpoint); these tests failed on that code.
 *
 * The other person's request is a real request sent from a separate PHP
 * process (tests/Support/concurrent-request.php) with its own database
 * session, as in PurchaseOrderConcurrencyTest (D3). Where two requests
 * overlap, the test's own request is paused at an exact point:
 *
 * - "before it locks or writes the order": the other request commits first;
 * - "before it writes the order": the other request is started and the test
 *   waits until it is blocked by the paused request's row lock (seen in
 *   information_schema.PROCESSLIST), then lets the paused request commit;
 * - "when its transaction begins": the other request commits first.
 *
 * Forms and versions are read from the real edit and order pages, exactly
 * as a browser would send them. The other session only sees committed rows,
 * so this class does not use RefreshDatabase: it rebuilds the test database
 * before and after every test. Runs only on chicago_chicken_inventory_test.
 */
class PurchaseOrderStaleVersionTest extends TestCase
{
    use CreatesPurchaseOrders;
    use ReadsOrderVersions;

    private User $staff;
    private User $otherStaff;
    private Supplier $supplier;
    private User $supplierUser;
    private Supplier $otherSupplier;
    private User $otherSupplierUser;
    private InventoryItem $chicken;
    private InventoryItem $oil;
    private InventoryItem $tomato;
    private Purchase $order;

    // What the other request returned
    private array $other = [];

    // The other request while it runs in the background
    private ?array $running = null;

    // Whether the other request had to wait for the paused request's lock
    private bool $otherWaited = false;

    protected function setUp(): void
    {
        parent::setUp();   // TestCase refuses any database not ending in _test

        $this->rebuildTestDatabase();

        $this->staff = User::factory()->create(['role' => 'staff', 'name' => 'Staff Sam']);
        $this->otherStaff = User::factory()->create(['role' => 'staff', 'name' => 'Staff Tina']);
        $this->supplier = Supplier::create(['name' => 'Fresh Farm', 'email' => 'orders@freshfarm.test']);
        $this->supplierUser = $this->supplierPortalAccount($this->supplier);
        $this->otherSupplier = Supplier::create(['name' => 'Green Valley', 'email' => 'sales@greenvalley.test']);
        $this->otherSupplierUser = $this->supplierPortalAccount($this->otherSupplier);

        $this->chicken = InventoryItem::create(['item_name' => 'Chicken breast', 'category' => 'Food', 'unit' => 'kg', 'quantity' => 5, 'minimum_stock' => 1, 'unit_price' => 8.50]);
        $this->oil = InventoryItem::create(['item_name' => 'Olive oil', 'category' => 'Food', 'unit' => 'litre', 'quantity' => 5, 'minimum_stock' => 1, 'unit_price' => 7.00]);
        $this->tomato = InventoryItem::create(['item_name' => 'Tomatoes', 'category' => 'Food', 'unit' => 'kg', 'quantity' => 5, 'minimum_stock' => 1, 'unit_price' => 7.00]);

        // Waiting for Fresh Farm: 10 kg chicken (RM 85.00) + 2 litres oil (RM 14.00)
        $this->order = $this->orderWithItems(
            ['supplier_id' => $this->supplier->id, 'status' => 'pending', 'approval_status' => 'pending', 'notes' => 'Original note'],
            [
                ['inventory_item_id' => $this->chicken->id, 'item_name' => 'Chicken breast', 'quantity' => 10, 'unit' => 'kg', 'unit_price' => 8.50],
                ['inventory_item_id' => $this->oil->id, 'item_name' => 'Olive oil', 'quantity' => 2, 'unit' => 'litres', 'unit_price' => 7.00],
            ]
        );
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

    // ----- C5: two staff members edit the same order -----

    // Sam opened the edit form, then Tina saved her changes. Sam's save from
    // the older form is refused: Tina's quantity, added line and notes stay,
    // nobody is told the order was updated again, and Sam gets the form back
    // with the order as it is now, from which he can save.
    public function test_a_stale_edit_form_is_refused_and_another_staff_members_saved_changes_are_kept(): void
    {
        $samsForm = $this->openEditForm($this->staff);
        $tinasForm = $this->openEditForm($this->otherStaff);
        $this->assertSame($samsForm['version'] ?? null, $tinasForm['version'] ?? null);

        $tinasForm['items'][0]['quantity'] = '12';
        $tinasForm['items'][2] = ['inventory_item_id' => (string) $this->tomato->id, 'quantity' => '3'];
        $tinasForm['notes'] = 'Deliver before 9am';
        $this->otherRequest('PUT', route('purchases.update', $this->order, false), $this->otherStaff, $tinasForm);

        $this->assertSame("Purchase order {$this->order->po_number} updated.", $this->other['success']);
        $this->assertLines(['Chicken breast' => '12.00', 'Olive oil' => '2.00', 'Tomatoes' => '3.00'], '137.00');

        $samsForm['notes'] = 'Use the back door';
        $this->actingAs($this->staff)
            ->put(route('purchases.update', $this->order), $samsForm)
            ->assertRedirect(route('purchases.edit', $this->order))
            ->assertSessionHas('error', $this->changedMessage())
            ->assertSessionMissing('success')
            ->assertSessionHasNoErrors();

        // Tina's changes stay
        $this->assertLines(['Chicken breast' => '12.00', 'Olive oil' => '2.00', 'Tomatoes' => '3.00'], '137.00');
        $this->assertSame('Deliver before 9am', $this->order->fresh()->notes);

        // Only Tina's save was logged and sent to the supplier
        $this->assertSame(1, ActivityLog::where('module', 'purchase')->where('action', 'updated')->count());
        $this->assertSame(1, $this->supplierUser->notifications()->where('data->title', 'Purchase order updated')->count());

        // The reloaded form shows Tina's order with a new version, and Sam can save from it
        $reloaded = $this->openEditForm($this->staff);
        $this->assertNotSame($samsForm['version'] ?? null, $reloaded['version'] ?? null);
        $this->assertSame('Deliver before 9am', $reloaded['notes']);
        $this->assertSame(['12', '2', '3'], array_column($reloaded['items'], 'quantity'));

        $reloaded['notes'] = 'Use the back door';
        $this->actingAs($this->staff)
            ->put(route('purchases.update', $this->order), $reloaded)
            ->assertSessionHas('success', "Purchase order {$this->order->po_number} updated.");

        $this->assertSame('Use the back door', $this->order->fresh()->notes);
        $this->assertLines(['Chicken breast' => '12.00', 'Olive oil' => '2.00', 'Tomatoes' => '3.00'], '137.00');
    }

    // Tina moved the order to another supplier; Sam's older form cannot move
    // it straight back
    public function test_a_stale_edit_form_cannot_move_the_order_back_to_the_previous_supplier(): void
    {
        $samsForm = $this->openEditForm($this->staff);
        $tinasForm = $this->openEditForm($this->otherStaff);

        $tinasForm['supplier_id'] = (string) $this->otherSupplier->id;
        $this->otherRequest('PUT', route('purchases.update', $this->order, false), $this->otherStaff, $tinasForm);
        $this->assertSame($this->otherSupplier->id, $this->order->fresh()->supplier_id);

        $samsForm['notes'] = 'Use the back door';
        $this->actingAs($this->staff)
            ->put(route('purchases.update', $this->order), $samsForm)
            ->assertRedirect(route('purchases.edit', $this->order))
            ->assertSessionHas('error', $this->changedMessage());

        $order = $this->order->fresh();
        $this->assertSame($this->otherSupplier->id, $order->supplier_id);
        $this->assertSame('Original note', $order->notes);
        $this->assertSame('pending', $order->approval_status);
    }

    // Tina and Sam change different things. The whole of Sam's later save is
    // refused: nothing from it is merged into Tina's version.
    public function test_concurrent_edits_of_different_fields_refuse_the_whole_later_save(): void
    {
        $samsForm = $this->openEditForm($this->staff);
        $tinasForm = $this->openEditForm($this->otherStaff);

        $tinasForm['notes'] = 'Deliver before 9am';
        $this->otherRequest('PUT', route('purchases.update', $this->order, false), $this->otherStaff, $tinasForm);
        $this->assertSame("Purchase order {$this->order->po_number} updated.", $this->other['success']);

        $samsForm['items'][0]['quantity'] = '15';
        $this->actingAs($this->staff)
            ->put(route('purchases.update', $this->order), $samsForm)
            ->assertRedirect(route('purchases.edit', $this->order))
            ->assertSessionHas('error', $this->changedMessage());

        $this->assertLines(['Chicken breast' => '10.00', 'Olive oil' => '2.00'], '99.00');
        $this->assertSame('Deliver before 9am', $this->order->fresh()->notes);
        $this->assertSame(0, $this->supplierUser->notifications()->where('data->title', 'Purchase order updated')->count());
    }

    // When Tina removed a line that Sam's older form still has, Sam is told
    // the order changed (no longer "Item 2 does not belong to this order")
    public function test_a_stale_form_with_a_line_another_staff_member_removed_is_told_the_order_changed(): void
    {
        $samsForm = $this->openEditForm($this->staff);
        $tinasForm = $this->openEditForm($this->otherStaff);

        unset($tinasForm['items'][1]);
        $this->otherRequest('PUT', route('purchases.update', $this->order, false), $this->otherStaff, $tinasForm);
        $this->assertLines(['Chicken breast' => '10.00'], '85.00');

        $samsForm['notes'] = 'Use the back door';
        $this->actingAs($this->staff)
            ->put(route('purchases.update', $this->order), $samsForm)
            ->assertRedirect(route('purchases.edit', $this->order))
            ->assertSessionHas('error', $this->changedMessage())
            ->assertSessionHasNoErrors();

        $this->assertLines(['Chicken breast' => '10.00'], '85.00');
        $this->assertSame('Original note', $this->order->fresh()->notes);
    }

    // Sam's save is already under way (checked and priced) when Tina's save
    // commits. Sam's save is refused on the locked order: the order is Tina's
    // version and its total is the sum of its lines.
    public function test_an_edit_overlapping_another_edit_is_refused_and_the_total_matches_the_lines(): void
    {
        $samsForm = $this->openEditForm($this->staff);
        $tinasForm = $this->openEditForm($this->otherStaff);

        // Tina: 12 kg chicken, oil removed (total RM 102.00)
        $tinasForm['items'][0]['quantity'] = '12';
        unset($tinasForm['items'][1]);

        // Sam: 11 kg chicken, oil kept as it was on his form
        $samsForm['items'][0]['quantity'] = '11';

        $this->beforeItLocksOrWritesTheOrder(fn () => $this->otherRequest('PUT', route('purchases.update', $this->order, false), $this->otherStaff, $tinasForm));

        $this->actingAs($this->staff)
            ->put(route('purchases.update', $this->order), $samsForm)
            ->assertRedirect(route('purchases.edit', $this->order))
            ->assertSessionHas('error', $this->changedMessage())
            ->assertSessionMissing('success');

        $this->assertSame("Purchase order {$this->order->po_number} updated.", $this->other['success']);

        $order = $this->order->fresh('items');
        $this->assertLines(['Chicken breast' => '12.00'], '102.00');
        $this->assertSame('102.00', $order->items->sole()->subtotal);
        $this->assertEquals((float) $order->total_cost, (float) $order->items->sum('subtotal'));
        $this->assertSame(1, ActivityLog::where('module', 'purchase')->where('action', 'updated')->count());
    }

    // Both opened the same version. Sam's save holds the order; Tina's save
    // waits for it, and is then refused because the lines it was based on
    // have changed.
    public function test_an_edit_that_waited_for_another_edit_of_the_lines_is_refused_after_it(): void
    {
        $samsForm = $this->openEditForm($this->staff);
        $tinasForm = $this->openEditForm($this->otherStaff);

        // Sam: 11 kg chicken and 3 kg tomatoes added
        $samsForm['items'][0]['quantity'] = '11';
        $samsForm['items'][2] = ['inventory_item_id' => (string) $this->tomato->id, 'quantity' => '3'];

        // Tina: oil removed
        unset($tinasForm['items'][1]);

        $this->beforeItWritesTheOrder(fn () => $this->startOtherRequest('PUT', route('purchases.update', $this->order, false), $this->otherStaff, $tinasForm));

        $this->actingAs($this->staff)
            ->put(route('purchases.update', $this->order), $samsForm)
            ->assertSessionHas('success', "Purchase order {$this->order->po_number} updated.");

        $this->finishOtherRequest();
        $this->assertTrue($this->otherWaited, "Tina's save should wait for the lock held by Sam's save.");
        $this->assertSame(302, $this->other['status']);
        $this->assertSame(route('purchases.edit', $this->order, false), parse_url($this->other['location'], PHP_URL_PATH));
        $this->assertSame($this->changedMessage(), $this->other['error']);
        $this->assertNull($this->other['success']);

        // Sam's version, whole and consistent
        $order = $this->order->fresh('items');
        $this->assertLines(['Chicken breast' => '11.00', 'Olive oil' => '2.00', 'Tomatoes' => '3.00'], '128.50');
        $this->assertEquals((float) $order->total_cost, (float) $order->items->sum('subtotal'));
    }

    // ----- C6: the supplier answers an order changed after their page was shown -----

    public function test_a_supplier_approval_from_a_page_shown_before_a_staff_edit_is_refused(): void
    {
        // The supplier's page shows 10 kg chicken and RM 99.00
        $version = $this->supplierPageVersion($this->order, $this->supplierUser);
        $this->assertNotNull($version);

        // Staff change the chicken to 50 kg while that page is open
        $this->staffChangeChickenTo('50');
        $this->assertSame(1, $this->supplierUser->notifications()->where('data->title', 'Purchase order updated')->count());

        $this->actingAs($this->supplierUser)
            ->from(route('supplier.orders.pending'))
            ->patch(route('supplier.orders.approve', $this->order), ['version' => $version])
            ->assertRedirect(route('supplier.orders.show', $this->order))
            ->assertSessionHas('error', $this->supplierChangedMessage('approval'))
            ->assertSessionMissing('success');

        $this->assertStillWaiting();

        // The reloaded page shows the 50 kg order; approving that is accepted
        $current = $this->supplierPageVersion($this->order, $this->supplierUser);
        $this->assertNotSame($version, $current);
        $this->actingAs($this->supplierUser)->get(route('supplier.orders.show', $this->order))->assertSee('RM 439.00');

        $this->actingAs($this->supplierUser)
            ->patch(route('supplier.orders.approve', $this->order), ['version' => $current])
            ->assertSessionHas('success', "Purchase Order {$this->order->po_number} approved. Chicago Chicken City has been notified.");

        $this->assertSame('approved', $this->order->fresh()->approval_status);
        $this->assertLines(['Chicken breast' => '50.00', 'Olive oil' => '2.00'], '439.00');
    }

    public function test_a_supplier_rejection_from_a_page_shown_before_a_staff_edit_is_refused(): void
    {
        $version = $this->supplierPageVersion($this->order, $this->supplierUser);

        $this->staffChangeChickenTo('50');

        $this->actingAs($this->supplierUser)
            ->patch(route('supplier.orders.reject', $this->order), ['version' => $version, 'rejection_reason' => 'We only have 10 kg this week'])
            ->assertRedirect(route('supplier.orders.show', $this->order))
            ->assertSessionHas('error', $this->supplierChangedMessage('rejection'))
            ->assertSessionHasNoErrors();

        $this->assertStillWaiting();
        $this->assertNull($this->order->fresh()->rejection_reason);
    }

    // The pending list (and dashboard) fill the dialogs from each row's
    // buttons, which carry the version the row shows
    public function test_a_supplier_approval_from_a_pending_list_shown_before_a_staff_edit_is_refused(): void
    {
        $listed = $this->pendingListVersion($this->supplierUser);
        $this->assertSame($this->supplierPageVersion($this->order, $this->supplierUser), $listed);

        $this->staffChangeChickenTo('50');

        $this->actingAs($this->supplierUser)
            ->from(route('supplier.orders.pending'))
            ->patch(route('supplier.orders.approve', $this->order), ['version' => $listed])
            ->assertRedirect(route('supplier.orders.show', $this->order))
            ->assertSessionHas('error', $this->supplierChangedMessage('approval'));

        $this->assertStillWaiting();
        $this->assertNotSame($listed, $this->pendingListVersion($this->supplierUser));
    }

    // The supplier's approval is sent while a staff edit holds the order's
    // row lock (D3): it waits, and is then refused because the order it
    // would approve is no longer the one the supplier saw
    public function test_an_approval_sent_while_a_staff_edit_holds_the_order_is_refused_after_the_edit(): void
    {
        $version = $this->supplierPageVersion($this->order, $this->supplierUser);

        $samsForm = $this->openEditForm($this->staff);
        $samsForm['items'][0]['quantity'] = '50';

        $this->beforeItWritesTheOrder(fn () => $this->startOtherRequest('PATCH', route('supplier.orders.approve', $this->order, false), $this->supplierUser, ['version' => $version]));

        $this->actingAs($this->staff)
            ->put(route('purchases.update', $this->order), $samsForm)
            ->assertSessionHas('success', "Purchase order {$this->order->po_number} updated.");

        $this->finishOtherRequest();
        $this->assertTrue($this->otherWaited, 'The approval should wait for the lock held by the edit.');
        $this->assertSame(route('supplier.orders.show', $this->order, false), parse_url($this->other['location'], PHP_URL_PATH));
        $this->assertSame($this->supplierChangedMessage('approval'), $this->other['error']);
        $this->assertNull($this->other['success']);

        $this->assertStillWaiting();
        $this->assertLines(['Chicken breast' => '50.00', 'Olive oil' => '2.00'], '439.00');
    }

    // A double click sends the same approval, with the same version, twice.
    // The click that commits first records the decision; the other is told
    // it was already made. (Protected before C6 too: kept as a regression test.)
    public function test_a_double_clicked_approval_is_recorded_once(): void
    {
        $version = $this->supplierPageVersion($this->order, $this->supplierUser);

        $this->beforeItLocksOrWritesTheOrder(fn () => $this->otherRequest('PATCH', route('supplier.orders.approve', $this->order, false), $this->supplierUser, ['version' => $version]));

        $this->actingAs($this->supplierUser)
            ->from(route('supplier.orders.show', $this->order))
            ->patch(route('supplier.orders.approve', $this->order), ['version' => $version])
            ->assertSessionHas('error', "{$this->order->po_number} has already been approved. A decision cannot be changed.")
            ->assertSessionMissing('success');

        $this->assertSame("Purchase Order {$this->order->po_number} approved. Chicago Chicken City has been notified.", $this->other['success']);

        $this->assertSame('approved', $this->order->fresh()->approval_status);
        $this->assertSame(1, ActivityLog::where('action', 'approved')->count());
        $this->assertSame(1, $this->staff->notifications()->where('data->title', 'Order approved by supplier')->count());
    }

    // Moving the order to another supplier: the first supplier can no longer
    // see or answer it, whether the move happened before their request or
    // while it was being handled. The new supplier answers the order as it is.
    // (The same answers as before C6: kept as a regression test.)
    public function test_an_order_moved_to_another_supplier_can_only_be_answered_by_the_new_supplier(): void
    {
        $version = $this->supplierPageVersion($this->order, $this->supplierUser);

        // Moved while Fresh Farm's approval is being handled
        $tinasForm = $this->openEditForm($this->otherStaff);
        $tinasForm['supplier_id'] = (string) $this->otherSupplier->id;
        $this->whenTransactionBegins(fn () => $this->otherRequest('PUT', route('purchases.update', $this->order, false), $this->otherStaff, $tinasForm));

        $this->actingAs($this->supplierUser)
            ->from(route('supplier.orders.show', $this->order))
            ->patch(route('supplier.orders.approve', $this->order), ['version' => $version])
            ->assertSessionHas('error', "{$this->order->po_number} does not need a response.");

        $this->assertSame($this->otherSupplier->id, $this->order->fresh()->supplier_id);
        $this->assertStillWaiting();

        // Afterwards, Fresh Farm cannot reach it at all
        $this->actingAs($this->supplierUser)
            ->patch(route('supplier.orders.reject', $this->order), ['version' => $version, 'rejection_reason' => 'Not ours any more'])
            ->assertNotFound();
        $this->assertStillWaiting();

        // Green Valley answers the order as their page shows it
        $this->actingAs($this->otherSupplierUser)
            ->patch(route('supplier.orders.approve', $this->order), ['version' => $this->supplierPageVersion($this->order, $this->otherSupplierUser)])
            ->assertSessionHas('success', "Purchase Order {$this->order->po_number} approved. Chicago Chicken City has been notified.");

        $this->assertSame('approved', $this->order->fresh()->approval_status);
        $this->assertSame($this->otherSupplierUser->id, $this->order->fresh()->approval_responded_by);
    }

    // ----- Helpers -----

    private function changedMessage(): string
    {
        return "Purchase order {$this->order->po_number} was changed by someone else while you were editing it, so your changes were not saved. "
            . 'The form has been reloaded with the order as it is now: please check it and make your changes again.';
    }

    private function supplierChangedMessage(string $decision): string
    {
        return "Chicago Chicken City changed {$this->order->po_number} after you opened it, so your {$decision} was not sent. "
            . 'Please review the updated order before approving or rejecting it.';
    }

    // Tina changes the chicken quantity, from a separate request that commits
    private function staffChangeChickenTo(string $quantity): void
    {
        $tinasForm = $this->openEditForm($this->otherStaff);
        $tinasForm['items'][0]['quantity'] = $quantity;
        $this->otherRequest('PUT', route('purchases.update', $this->order, false), $this->otherStaff, $tinasForm);

        $this->assertSame("Purchase order {$this->order->po_number} updated.", $this->other['success']);
    }

    // No decision was recorded, logged or announced
    private function assertStillWaiting(): void
    {
        $order = $this->order->fresh();

        $this->assertSame('pending', $order->approval_status);
        $this->assertSame('pending', $order->status);
        $this->assertNull($order->approval_responded_at);
        $this->assertNull($order->approval_responded_by);
        $this->assertSame(0, ActivityLog::whereIn('action', ['approved', 'rejected'])->count());
        $this->assertSame(0, DB::table('notifications')->where('data', 'like', '%by supplier%')->count());
    }

    // The order's lines (item => quantity) and its stored total
    private function assertLines(array $lines, string $total): void
    {
        $order = $this->order->fresh('items');

        $this->assertSame($lines, $order->items->mapWithKeys(fn ($line) => [$line->item_name => $line->quantity])->all());
        $this->assertSame($total, $order->total_cost);
    }

    // The version on this order's Approve button in the supplier's pending list
    private function pendingListVersion(User $supplier): ?string
    {
        $html = $this->actingAs($supplier)->get(route('supplier.orders.pending'))->assertOk()->getContent();
        $path = '//button[@data-decision="approve"][@data-action="' . route('supplier.orders.approve', $this->order) . '"]';
        /** @var DOMElement|null $button */
        $button = $this->xpath($html)->query($path)->item(0);

        $this->assertNotNull($button, 'The pending list should have an Approve button for the order.');

        return $button->getAttribute('data-version') ?: null;
    }

    // Open the order's edit page as this user and read the form exactly as
    // the browser would send it: named inputs, selected options and text
    // areas, but not disabled fields or the hidden template row
    private function openEditForm(User $as): array
    {
        $html = $this->actingAs($as)->get(route('purchases.edit', $this->order))->assertOk()->getContent();

        $xpath = $this->xpath($html);
        $forms = $xpath->query('//form[@action="' . route('purchases.update', $this->order) . '"]');
        $this->assertSame(1, $forms->length, 'The edit page should have one purchase order form.');

        $pairs = [];
        $fields = $xpath->query('(.//input | .//select | .//textarea)[@name][not(@disabled)][not(ancestor::template)]', $forms->item(0));

        foreach ($fields as $field) {
            /** @var DOMElement $field */
            $name = $field->getAttribute('name');

            if (in_array($name, ['_token', '_method'], true)) {
                continue;
            }

            $value = match ($field->tagName) {
                'select' => ($selected = $xpath->query('.//option[@selected]', $field))->length ? $selected->item(0)->getAttribute('value') : '',
                'textarea' => $field->textContent,
                default => $field->getAttribute('value'),
            };

            $pairs[] = rawurlencode($name) . '=' . rawurlencode($value);
        }

        parse_str(implode('&', $pairs), $form);

        return $form;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();

        return new DOMXPath($document);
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

    // Pause the test's request when its first database transaction begins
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
