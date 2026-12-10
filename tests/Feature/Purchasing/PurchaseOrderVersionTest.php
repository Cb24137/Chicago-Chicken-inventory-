<?php

namespace Tests\Feature\Purchasing;

use App\Models\ActivityLog;
use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Purchasing\PurchaseOrderLines;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesPurchaseOrders;
use Tests\Concerns\ReadsOrderVersions;
use Tests\TestCase;

/**
 * C5 and C6: the order version that purchase-order edit forms and supplier
 * decisions carry. A save or decision without a valid version is refused,
 * the version survives ordinary validation errors, and a refused stale
 * request gets the order as it is now, with a fresh version.
 *
 * Requests that overlap, from separate database sessions, are tested in
 * PurchaseOrderStaleVersionTest. These tests failed on the code before C5/C6.
 */
class PurchaseOrderVersionTest extends TestCase
{
    use CreatesPurchaseOrders;
    use ReadsOrderVersions;
    use RefreshDatabase;

    private const OUTDATED_FORM = 'Your changes were not saved because this edit form was out of date or incomplete. '
        . 'The form has been reloaded with the order as it is now: please check it and make your changes again.';

    private User $staff;
    private Supplier $supplier;
    private User $supplierUser;
    private Supplier $otherSupplier;
    private InventoryItem $chicken;
    private InventoryItem $oil;
    private InventoryItem $tomato;
    private Purchase $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => 'staff']);
        $this->supplier = Supplier::create(['name' => 'Fresh Farm', 'email' => 'orders@freshfarm.test']);
        $this->supplierUser = $this->supplierPortalAccount($this->supplier);
        $this->otherSupplier = Supplier::create(['name' => 'Green Valley', 'email' => 'sales@greenvalley.test']);
        $this->supplierPortalAccount($this->otherSupplier);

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

    // ---------- The version ----------

    // Deterministic, and it covers what staff edit and the supplier approves
    // (supplier, notes, lines), but not the status, approval or stock fields,
    // which D3 checks separately
    public function test_the_version_covers_the_supplier_notes_and_lines_but_not_status_approval_or_stock(): void
    {
        $version = fn () => app(PurchaseOrderLines::class)->version(Purchase::with('items')->findOrFail($this->order->id));
        $original = $version();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $original);
        $this->assertSame($original, $version());

        // Not part of the version
        $this->order->forceFill([
            'status' => 'received', 'approval_status' => 'approved', 'approval_responded_at' => now(),
            'approval_responded_by' => $this->supplierUser->id, 'stock_added_at' => now(), 'received_at' => now(),
            'expiry_date' => '2027-01-31', 'total_cost' => '1.00', 'rejection_reason' => 'x',
        ])->saveQuietly();
        DB::table('purchase_items')->where('purchase_id', $this->order->id)->update(['stock_added_quantity' => 10, 'subtotal' => 1]);
        $this->assertSame($original, $version());

        // Each of these is a new version
        $line = fn () => DB::table('purchase_items')->where('purchase_id', $this->order->id)->orderBy('id');
        $changes = [
            'supplier' => fn () => DB::table('purchases')->where('id', $this->order->id)->update(['supplier_id' => $this->otherSupplier->id]),
            'notes' => fn () => DB::table('purchases')->where('id', $this->order->id)->update(['notes' => 'Changed']),
            'notes cleared' => fn () => DB::table('purchases')->where('id', $this->order->id)->update(['notes' => null]),
            'quantity' => fn () => $line()->limit(1)->update(['quantity' => 11]),
            'unit price' => fn () => $line()->limit(1)->update(['unit_price' => 9]),
            'unit' => fn () => $line()->limit(1)->update(['unit' => 'g']),
            'item' => fn () => $line()->limit(1)->update(['inventory_item_id' => $this->tomato->id]),
            'product name' => fn () => $line()->limit(1)->update(['item_name' => 'Tomatoes']),
            'unlinked' => fn () => $line()->limit(1)->update(['inventory_item_id' => null]),
            'line added' => fn () => DB::table('purchase_items')->insert(['purchase_id' => $this->order->id, 'item_name' => 'Tomatoes', 'quantity' => 3, 'unit' => 'kg', 'unit_price' => 7, 'subtotal' => 21]),
            'line removed' => fn () => $line()->limit(1)->delete(),
        ];

        $seen = [$original];

        foreach ($changes as $change => $apply) {
            $apply();
            $this->assertNotContains($version(), $seen, "Changing the {$change} should give a new version.");
            $seen[] = $version();
        }
    }

    // ---------- Staff edits ----------

    public function test_an_edit_from_a_current_form_is_saved(): void
    {
        $this->actingAs($this->staff)
            ->put(route('purchases.update', $this->order), $this->withEditFormVersion($this->order, $this->form('12', 'Back door')))
            ->assertRedirect(route('purchases.show', $this->order))
            ->assertSessionHas('success', "Purchase order {$this->order->po_number} updated.");

        $this->assertSame('Back door', $this->order->fresh()->notes);
        $this->assertSame('116.00', $this->order->fresh()->total_cost);   // 12 × 8.50 + 2 × 7.00
    }

    public function test_an_edit_without_a_version_is_refused_and_the_form_is_reloaded(): void
    {
        $this->actingAs($this->staff)
            ->put(route('purchases.update', $this->order), $this->form('12', 'Back door'))
            ->assertRedirect(route('purchases.edit', $this->order))
            ->assertSessionHas('error', self::OUTDATED_FORM)
            ->assertSessionHasNoErrors();

        $this->assertUnchanged();

        // The form is shown with the order as it is now (not the refused
        // input) and its current version
        $this->assertNull(session()->getOldInput('notes'));
        $page = $this->get(route('purchases.edit', $this->order))->assertOk()->assertSee(self::OUTDATED_FORM);
        $this->assertSame($this->currentVersion(), $this->fieldValue($page->getContent(), 'version'));
        $page->assertSee('Original note');
    }

    public function test_an_edit_with_an_invalid_version_is_refused(): void
    {
        $current = $this->currentVersion();

        foreach (['', 'abc', str_repeat('g', 64), strtoupper($current), $current . '0', ['not', 'text']] as $invalid) {
            $this->actingAs($this->staff)
                ->put(route('purchases.update', $this->order), $this->form('12', 'Back door') + ['version' => $invalid])
                ->assertRedirect(route('purchases.edit', $this->order))
                ->assertSessionHas('error', self::OUTDATED_FORM);
        }

        // Well formed, but not this order's version
        $this->put(route('purchases.update', $this->order), $this->form('12', 'Back door') + ['version' => str_repeat('a', 64)])
            ->assertRedirect(route('purchases.edit', $this->order))
            ->assertSessionHas('error', $this->changedMessage());

        $this->assertUnchanged();
    }

    public function test_json_edits_without_the_current_version_get_a_validation_error(): void
    {
        $this->actingAs($this->staff)
            ->putJson(route('purchases.update', $this->order), $this->form('12', 'Back door'))
            ->assertStatus(422)
            ->assertJsonPath('errors.version', [self::OUTDATED_FORM]);

        $this->putJson(route('purchases.update', $this->order), $this->form('12', 'Back door') + ['version' => str_repeat('a', 64)])
            ->assertStatus(422)
            ->assertJsonPath('errors.version', [$this->changedMessage()]);

        $this->assertUnchanged();
    }

    // Sam's form fails validation. While he corrects it, the order changes.
    // The form he gets back keeps the version he opened, so his corrected
    // save is refused instead of overwriting the change.
    public function test_the_version_survives_a_validation_error(): void
    {
        $opened = $this->editFormVersion($this->order, $this->staff);

        $this->from(route('purchases.edit', $this->order))
            ->put(route('purchases.update', $this->order), $this->form('0', 'Back door') + ['version' => $opened])
            ->assertRedirect(route('purchases.edit', $this->order))
            ->assertSessionHasErrors(['items.0.quantity' => 'Item 1: the quantity must be greater than zero.']);

        // Someone else changes the notes in the meantime
        Purchase::findOrFail($this->order->id)->update(['notes' => 'Changed by Tina']);
        $this->assertNotSame($opened, $this->currentVersion());

        // The form shown again has Sam's input and the version he opened
        $page = $this->get(route('purchases.edit', $this->order))->assertOk()->assertSee('Back door');
        $this->assertSame($opened, $this->fieldValue($page->getContent(), 'version'));

        $this->put(route('purchases.update', $this->order), $this->form('12', 'Back door') + ['version' => $opened])
            ->assertRedirect(route('purchases.edit', $this->order))
            ->assertSessionHas('error', $this->changedMessage());

        $this->assertSame('Changed by Tina', $this->order->fresh()->notes);
        $this->assertSame('99.00', $this->order->fresh()->total_cost);
    }

    // A refused stale save gets the current order and a fresh version, and
    // the save then works
    public function test_a_refused_stale_edit_gets_a_fresh_version_that_can_be_saved(): void
    {
        $opened = $this->editFormVersion($this->order, $this->staff);
        Purchase::findOrFail($this->order->id)->update(['notes' => 'Changed by Tina']);

        $this->put(route('purchases.update', $this->order), $this->form('12', 'Back door') + ['version' => $opened])
            ->assertRedirect(route('purchases.edit', $this->order))
            ->assertSessionHas('error', $this->changedMessage());

        $page = $this->get(route('purchases.edit', $this->order))->assertOk()->assertSee($this->changedMessage())->assertSee('Changed by Tina');
        $fresh = $this->fieldValue($page->getContent(), 'version');
        $this->assertSame($this->currentVersion(), $fresh);
        $this->assertNotSame($opened, $fresh);

        $this->put(route('purchases.update', $this->order), $this->form('12', 'Back door') + ['version' => $fresh])
            ->assertSessionHas('success', "Purchase order {$this->order->po_number} updated.");
        $this->assertSame('Back door', $this->order->fresh()->notes);
    }

    // ---------- Supplier decisions ----------

    public function test_supplier_decisions_from_the_current_page_are_recorded(): void
    {
        $second = $this->orderWithItem(['supplier_id' => $this->supplier->id, 'status' => 'pending', 'approval_status' => 'pending',
            'inventory_item_id' => $this->tomato->id, 'item_name' => 'Tomatoes', 'quantity' => 3, 'unit' => 'kg', 'unit_price' => 7]);

        $this->actingAs($this->supplierUser)
            ->patch(route('supplier.orders.approve', $this->order), ['version' => $this->supplierPageVersion($this->order)])
            ->assertSessionHas('success', "Purchase Order {$this->order->po_number} approved. Chicago Chicken City has been notified.");

        $this->patch(route('supplier.orders.reject', $second), ['version' => $this->supplierPageVersion($second), 'rejection_reason' => 'No tomatoes this week'])
            ->assertSessionHas('success', "Purchase Order {$second->po_number} rejected. Chicago Chicken City has been notified of your reason.");

        $this->assertSame('approved', $this->order->fresh()->approval_status);
        $this->assertSame(['rejected', 'No tomatoes this week'], [$second->fresh()->approval_status, $second->fresh()->rejection_reason]);
    }

    public function test_supplier_decisions_without_a_valid_version_are_refused(): void
    {
        $this->actingAs($this->supplierUser);
        $incomplete = "Your response to {$this->order->po_number} was not sent because the page you used was out of date or incomplete. "
            . 'Please review the order and respond again.';

        foreach ([[], ['version' => ''], ['version' => 'abc'], ['version' => ['not', 'text']], ['version' => strtoupper($this->currentVersion())]] as $sent) {
            $this->from(route('supplier.orders.pending'))
                ->patch(route('supplier.orders.approve', $this->order), $sent)
                ->assertRedirect(route('supplier.orders.show', $this->order))
                ->assertSessionHas('error', $incomplete);

            $this->patch(route('supplier.orders.reject', $this->order), $sent + ['rejection_reason' => 'Out of stock'])
                ->assertRedirect(route('supplier.orders.show', $this->order))
                ->assertSessionHas('error', $incomplete);
        }

        // Well formed, but not this order's version
        $this->patch(route('supplier.orders.approve', $this->order), ['version' => str_repeat('a', 64)])
            ->assertSessionHas('error', "Chicago Chicken City changed {$this->order->po_number} after you opened it, so your approval was not sent. Please review the updated order before approving or rejecting it.");
        $this->patch(route('supplier.orders.reject', $this->order), ['version' => str_repeat('a', 64), 'rejection_reason' => 'Out of stock'])
            ->assertSessionHas('error', "Chicago Chicken City changed {$this->order->po_number} after you opened it, so your rejection was not sent. Please review the updated order before approving or rejecting it.");

        $order = $this->order->fresh();
        $this->assertSame('pending', $order->approval_status);
        $this->assertNull($order->approval_responded_at);
        $this->assertNull($order->rejection_reason);
        $this->assertSame(0, ActivityLog::whereIn('action', ['approved', 'rejected'])->count());
        $this->assertSame(0, $this->staff->notifications()->count());
    }

    // The supplier's reason is too short. While they fix it, staff change the
    // order. The reject form shown again keeps the version they opened, so
    // the corrected rejection is refused; the approve button has the new one.
    public function test_the_version_survives_a_rejection_reason_error(): void
    {
        $opened = $this->supplierPageVersion($this->order, $this->supplierUser);

        $this->patch(route('supplier.orders.reject', $this->order), ['version' => $opened, 'rejection_reason' => 'no'])
            ->assertRedirect(route('supplier.orders.show', $this->order) . '#respond')
            ->assertSessionHasErrors('rejection_reason');

        Purchase::findOrFail($this->order->id)->update(['notes' => 'Changed by staff']);
        $current = $this->currentVersion();

        $html = $this->get(route('supplier.orders.show', $this->order))->assertOk()->assertSee('data-open-on-load', false)->getContent();
        $this->assertSame($opened, $this->fieldValue($html, 'version', '//dialog[@id="reject-dialog"]'));
        $this->assertSame($current, $this->fieldValue($html, 'version', '//dialog[@id="approve-dialog"]'));

        $this->patch(route('supplier.orders.reject', $this->order), ['version' => $opened, 'rejection_reason' => 'Out of stock this week'])
            ->assertRedirect(route('supplier.orders.show', $this->order))
            ->assertSessionHas('error', "Chicago Chicken City changed {$this->order->po_number} after you opened it, so your rejection was not sent. Please review the updated order before approving or rejecting it.");

        $this->assertSame('pending', $this->order->fresh()->approval_status);
    }

    // Every Approve and Reject button and form carries the version of the
    // order it shows: the order page, the pending list and the dashboard
    public function test_the_supplier_pages_carry_the_order_version(): void
    {
        $version = $this->currentVersion();
        $this->actingAs($this->supplierUser);

        $show = $this->xpath($this->get(route('supplier.orders.show', $this->order))->assertOk()->getContent());
        $this->assertSame([$version, $version], $this->values($show, '//form[@data-decision-form]//input[@name="version"]/@value'));
        $this->assertSame(array_fill(0, 4, $version), $this->values($show, '//button[@data-decision]/@data-version'));

        foreach (['supplier.orders.pending', 'supplier.dashboard'] as $page) {
            $list = $this->xpath($this->get(route($page))->assertOk()->getContent());
            $this->assertSame([$version, $version], $this->values($list, '//button[@data-decision]/@data-version'), $page);
            $this->assertSame(['', ''], $this->values($list, '//form[@data-decision-form]//input[@name="version"]/@value'), $page);
        }

        // The dialogs take the version from the button that opened them
        $this->assertStringContainsString("getAttribute('data-version')", file_get_contents(public_path('js/supplier-orders.js')));
    }

    // The pending list and the supplier dashboard get the version of each
    // order they list from their controller (stage C), and every row's
    // Approve and Reject buttons carry the version of the order in that row,
    // on each page of the list
    public function test_the_pending_list_and_dashboard_get_each_rows_version_from_the_controller(): void
    {
        // 11 more orders waiting for Fresh Farm, each with other lines and so
        // another version, and one waiting for Green Valley (never listed)
        $waiting = collect([$this->order]);

        for ($quantity = 1; $quantity <= 11; $quantity++) {
            $waiting->push($this->orderWithItems(
                ['supplier_id' => $this->supplier->id, 'status' => 'pending', 'approval_status' => 'pending'],
                [['inventory_item_id' => $this->chicken->id, 'item_name' => 'Chicken breast', 'quantity' => $quantity, 'unit' => 'kg', 'unit_price' => 8.50]]
            ));
        }

        $this->orderWithItems(
            ['supplier_id' => $this->otherSupplier->id, 'status' => 'pending', 'approval_status' => 'pending'],
            [['inventory_item_id' => $this->tomato->id, 'item_name' => 'Tomatoes', 'quantity' => 3, 'unit' => 'kg', 'unit_price' => 7.00]]
        );

        $lines = app(PurchaseOrderLines::class);
        $versions = $waiting->mapWithKeys(fn (Purchase $order) => [
            $order->id => $lines->version(Purchase::with('items')->findOrFail($order->id)),
        ])->all();
        $this->assertCount(12, array_unique($versions));

        // Oldest first (the same purchase date, so by id): 10 on the first
        // page of the list, 2 on the second, the first 10 on the dashboard
        $ids = array_keys($versions);
        $pages = [
            'pending list, page 1' => [route('supplier.orders.pending'), array_slice($ids, 0, 10)],
            'pending list, page 2' => [route('supplier.orders.pending', ['page' => 2]), array_slice($ids, 10)],
            'dashboard' => [route('supplier.dashboard'), array_slice($ids, 0, 10)],
        ];

        $this->actingAs($this->supplierUser);

        foreach ($pages as $page => [$url, $listed]) {
            $response = $this->get($url)->assertOk();

            $this->assertSame(array_intersect_key($versions, array_flip($listed)), $response->viewData('orderVersions'), $page);

            $xpath = $this->xpath($response->getContent());
            $this->assertCount(2 * count($listed), $this->values($xpath, '//button[@data-decision]/@data-version'), $page);

            foreach ($listed as $id) {
                $number = Purchase::findOrFail($id)->po_number;

                $this->assertSame(
                    [$versions[$id], $versions[$id]],
                    $this->values($xpath, "//tr[.//a[normalize-space()='{$number}']]//button[@data-decision]/@data-version"),
                    "{$page}: {$number}"
                );
            }
        }
    }

    // ---------- Helpers ----------

    // The edit form with this chicken quantity and notes (oil unchanged)
    private function form(string $chicken, string $notes): array
    {
        [$chickenLine, $oilLine] = $this->order->items->all();

        return [
            'supplier_id' => $this->supplier->id,
            'notes' => $notes,
            'items' => [
                ['id' => $chickenLine->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => $chicken],
                ['id' => $oilLine->id, 'inventory_item_id' => $this->oil->id, 'quantity' => '2'],
            ],
        ];
    }

    private function currentVersion(): string
    {
        return app(PurchaseOrderLines::class)->version(Purchase::with('items')->findOrFail($this->order->id));
    }

    private function changedMessage(): string
    {
        return "Purchase order {$this->order->po_number} was changed by someone else while you were editing it, so your changes were not saved. "
            . 'The form has been reloaded with the order as it is now: please check it and make your changes again.';
    }

    // Nothing was saved, logged or sent to the supplier
    private function assertUnchanged(): void
    {
        $order = $this->order->fresh('items');

        $this->assertSame('Original note', $order->notes);
        $this->assertSame(['10.00', '2.00'], $order->items->pluck('quantity')->all());
        $this->assertSame('99.00', $order->total_cost);
        $this->assertSame(0, ActivityLog::where('module', 'purchase')->where('action', 'updated')->count());
        $this->assertSame(0, $this->supplierUser->notifications()->count());
    }

    // The value of the named input (inside $within, if given)
    private function fieldValue(string $html, string $name, string $within = ''): ?string
    {
        return $this->values($this->xpath($html), $within . '//input[@name="' . $name . '"]/@value')[0] ?? null;
    }

    private function values(DOMXPath $xpath, string $path): array
    {
        $values = [];

        foreach ($xpath->query($path) as $node) {
            $values[] = $node->nodeValue;
        }

        return $values;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();

        return new DOMXPath($document);
    }
}
