<?php

namespace Tests\Feature\Purchasing;

use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPurchaseOrders;
use Tests\Concerns\ReadsOrderVersions;
use Tests\TestCase;

/**
 * SQAD QA-02B: Correct Supplier Decisions and Order Status.
 *
 * Business rule (Option A): the supplier must approve a purchase order before
 * staff can mark it as ordered or receive it. Rejected and cancelled orders
 * are never fulfilled, a supplier can only decide on an order that has not
 * been ordered yet, and orders from before supplier approval existed (no
 * approval record) keep working as before.
 *
 * Replaces the characterization test that confirmed the defect: an order
 * could end up "received" and "rejected" with its stock still added.
 *
 * Runs on the separate test database (chicago_chicken_inventory_test).
 */
class QA02BSupplierApprovalRequiredTest extends TestCase
{
    use CreatesPurchaseOrders;
    use ReadsOrderVersions;
    use RefreshDatabase;

    private User $staff;
    private Supplier $supplier;
    private User $supplierUser;
    private InventoryItem $chicken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => 'staff', 'name' => 'Staff Sam']);
        $this->supplier = Supplier::create(['name' => 'Fresh Farm', 'email' => 'orders@freshfarm.test']);
        $this->supplierUser = $this->supplierPortalAccount($this->supplier);
        $this->chicken = InventoryItem::create([
            'item_name' => 'Chicken breast', 'category' => 'Food', 'unit' => 'kg',
            'quantity' => 5, 'minimum_stock' => 1, 'unit_price' => 8.50,
        ]);
    }

    // 10 kg of chicken breast from Fresh Farm, linked to the inventory item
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
            'status' => 'pending',
        ], $overrides));
    }

    // Placed by staff through the real order form
    private function placeOrder(string $quantity = '10'): Purchase
    {
        $this->actingAs($this->staff)->post(route('purchases.store'), [
            'supplier_id' => $this->supplier->id,
            'items' => [['inventory_item_id' => $this->chicken->id, 'quantity' => $quantity]],
        ])->assertSessionHasNoErrors();

        return Purchase::with('items')->latest('id')->firstOrFail();
    }

    private function approveAsSupplier(Purchase $order): void
    {
        $this->actingAs($this->supplierUser)
            ->patch(route('supplier.orders.approve', $order), $this->supplierDecision($order))
            ->assertSessionHas('success');
    }

    private function rejectAsSupplier(Purchase $order, string $reason = 'Cannot deliver this week'): void
    {
        $this->actingAs($this->supplierUser)
            ->patch(route('supplier.orders.reject', $order), $this->supplierDecision($order, ['rejection_reason' => $reason]))
            ->assertSessionHas('success');
    }

    // Stock, status and approval are exactly as before the request
    private function assertNothingFulfilled(Purchase $order, string $status, ?string $approval): void
    {
        $order->refresh()->load('items');

        $this->assertSame($status, $order->status);
        $this->assertSame($approval, $order->approval_status);
        $this->assertNull($order->stock_added_at);
        $this->assertNull($order->items->sole()->stock_added_quantity);
        $this->assertSame('5.00', $this->chicken->fresh()->quantity);
    }

    // ---------- Pending approval: fulfilment blocked on the server ----------

    public function test_an_order_awaiting_approval_cannot_be_marked_ordered_or_received(): void
    {
        $order = $this->placeOrder();
        $this->assertSame('pending', $order->approval_status);

        // Direct requests, as if the buttons had not been hidden
        $this->actingAs($this->staff)
            ->patch(route('purchases.ordered', $order))
            ->assertSessionHas('error', "{$order->po_number} is waiting for Fresh Farm to approve it. It can be marked as ordered once the supplier approves it.");

        $this->patch(route('purchases.receive', $order), ['expiry_date' => now()->addWeek()->toDateString()])
            ->assertSessionHas('error', "{$order->po_number} is waiting for Fresh Farm to approve it. It can be received once the supplier approves it.");

        $this->assertNothingFulfilled($order, 'pending', 'pending');
        $this->assertNull($order->received_at);
        $this->assertNull($order->expiry_date);
    }

    public function test_the_order_page_offers_no_fulfilment_until_the_supplier_approves(): void
    {
        $order = $this->placeOrder();

        $this->actingAs($this->staff)->get(route('purchases.show', $order))
            ->assertOk()
            ->assertDontSee('Mark as Ordered')
            ->assertDontSee('Mark as Received')
            ->assertSee('It can be marked as ordered or received once the supplier approves it.');

        $this->approveAsSupplier($order);

        $this->actingAs($this->staff)->get(route('purchases.show', $order))
            ->assertOk()
            ->assertSee('Mark as Ordered')
            ->assertSee('Mark as Received');
    }

    // ---------- The confirmed defect ----------

    // The sequence from the characterization test can no longer produce an
    // order that is both received and rejected
    public function test_the_confirmed_defect_received_and_rejected_can_no_longer_occur(): void
    {
        $order = $this->order();

        // Staff try to receive before the supplier answers: refused
        $this->actingAs($this->staff)
            ->patch(route('purchases.receive', $order))
            ->assertSessionHas('error');
        $this->assertNothingFulfilled($order, 'pending', 'pending');

        // The supplier can still reject it, because it was never received
        $this->rejectAsSupplier($order, 'We did not deliver this order');

        $this->assertNothingFulfilled($order, 'pending', 'rejected');
        $this->assertSame('We did not deliver this order', $order->rejection_reason);
        $this->assertSame(0, Purchase::where('status', 'received')->where('approval_status', 'rejected')->count());
    }

    // Older records that were ordered or received while still waiting (made
    // before this rule) can no longer be approved or rejected
    public function test_suppliers_cannot_decide_on_orders_already_ordered_or_received(): void
    {
        $ordered = $this->order(['status' => 'ordered', 'approval_status' => 'pending']);
        $received = $this->order([
            'status' => 'received', 'approval_status' => 'pending',
            'received_at' => now(), 'stock_added_at' => now(),
        ]);
        $this->chicken->update(['quantity' => 15]);   // the received order's stock

        foreach ([$ordered, $received] as $order) {
            $this->actingAs($this->supplierUser)
                ->patch(route('supplier.orders.reject', $order), ['rejection_reason' => 'We did not deliver this order'])
                ->assertSessionHas('error', "{$order->po_number} does not need a response.");

            $this->patch(route('supplier.orders.approve', $order))
                ->assertSessionHas('error', "{$order->po_number} does not need a response.");

            $order->refresh();
            $this->assertSame('pending', $order->approval_status);
            $this->assertNull($order->rejection_reason);
            $this->assertNull($order->approval_responded_at);

            $this->get(route('supplier.orders.show', $order))->assertOk()
                ->assertDontSee('Approve order')
                ->assertDontSee('Reject order')
                ->assertSee('can no longer be approved or rejected');
        }

        $this->assertSame('ordered', $ordered->status);
        $this->assertSame('received', $received->status);
        $this->assertSame('15.00', $this->chicken->fresh()->quantity);

        // They are not listed or counted as waiting for the supplier
        $this->get(route('supplier.orders.pending'))->assertOk()
            ->assertViewHas('orders', fn ($orders) => $orders->isEmpty());
        $this->assertSame(0, Purchase::awaitingApproval()->count());

        // Nor can staff receive the older "ordered" record without an approval
        $this->actingAs($this->staff)->patch(route('purchases.receive', $ordered))->assertSessionHas('error');
        $this->assertSame('ordered', $ordered->fresh()->status);
        $this->assertSame('15.00', $this->chicken->fresh()->quantity);
    }

    // ---------- Rejected and cancelled: blocked ----------

    public function test_rejected_orders_cannot_be_ordered_or_received(): void
    {
        $order = $this->placeOrder();
        $this->rejectAsSupplier($order);

        $this->actingAs($this->staff)
            ->patch(route('purchases.ordered', $order))
            ->assertSessionHas('error', "{$order->po_number} was rejected by the supplier. Revise and resubmit it, or cancel it.");

        $this->patch(route('purchases.receive', $order))
            ->assertSessionHas('error', "{$order->po_number} was rejected by the supplier. Revise and resubmit it, or cancel it, instead of receiving it.");

        $this->assertNothingFulfilled($order, 'pending', 'rejected');

        // A decision is final
        $this->actingAs($this->supplierUser)
            ->patch(route('supplier.orders.approve', $order))
            ->assertSessionHas('error', "{$order->po_number} has already been rejected. A decision cannot be changed.");
        $this->assertSame('rejected', $order->fresh()->approval_status);
    }

    public function test_cancelled_orders_cannot_be_fulfilled_or_decided(): void
    {
        // Cancelled while waiting for the supplier
        $waiting = $this->placeOrder();
        $this->actingAs($this->staff)->patch(route('purchases.cancel', $waiting))->assertSessionHas('success');

        $this->patch(route('purchases.ordered', $waiting))
            ->assertSessionHas('error', "{$waiting->po_number} is already Cancelled.");
        $this->patch(route('purchases.receive', $waiting))
            ->assertSessionHas('error', "{$waiting->po_number} is cancelled, so it cannot be received.");

        $this->actingAs($this->supplierUser)
            ->patch(route('supplier.orders.approve', $waiting))
            ->assertSessionHas('error', "{$waiting->po_number} was cancelled by Chicago Chicken City, so no response is needed.");
        $this->patch(route('supplier.orders.reject', $waiting), ['rejection_reason' => 'Too late now'])
            ->assertSessionHas('error', "{$waiting->po_number} was cancelled by Chicago Chicken City, so no response is needed.");

        $this->assertNothingFulfilled($waiting, 'cancelled', 'pending');

        // Cancelled after the supplier approved it: still never fulfilled
        $approved = $this->placeOrder();
        $this->approveAsSupplier($approved);
        $this->actingAs($this->staff)->patch(route('purchases.cancel', $approved))->assertSessionHas('success');

        $this->patch(route('purchases.ordered', $approved))->assertSessionHas('error');
        $this->patch(route('purchases.receive', $approved))->assertSessionHas('error');

        $this->assertNothingFulfilled($approved, 'cancelled', 'approved');
    }

    // ---------- Approved: valid transitions ----------

    public function test_an_approved_order_is_ordered_and_received_and_adds_stock_once(): void
    {
        $order = $this->placeOrder();
        $this->approveAsSupplier($order);

        // No longer waiting for the supplier
        $this->get(route('supplier.orders.pending'))->assertOk()
            ->assertViewHas('orders', fn ($orders) => $orders->isEmpty());

        $this->actingAs($this->staff)
            ->patch(route('purchases.ordered', $order))
            ->assertSessionHas('success', "Purchase order {$order->po_number} marked as ordered.");
        $this->assertSame('ordered', $order->fresh()->status);

        $this->patch(route('purchases.receive', $order))->assertSessionHas('success');

        // Receiving again changes nothing
        $this->patch(route('purchases.receive', $order))
            ->assertSessionHas('error', "{$order->po_number} has already been received.");

        $order->refresh()->load('items');
        $this->assertSame('received', $order->status);
        $this->assertSame('approved', $order->approval_status);
        $this->assertNotNull($order->stock_added_at);
        $this->assertSame('10.00', $order->items->sole()->stock_added_quantity);
        $this->assertSame('15.00', $this->chicken->fresh()->quantity);   // 5 + 10, once

        // The supplier cannot change a decision on a received order
        $this->actingAs($this->supplierUser)
            ->patch(route('supplier.orders.reject', $order), ['rejection_reason' => 'Changed our mind'])
            ->assertSessionHas('error', "{$order->po_number} has already been approved. A decision cannot be changed.");
        $this->assertSame('approved', $order->fresh()->approval_status);
    }

    public function test_an_approved_order_can_be_received_without_being_marked_ordered_first(): void
    {
        $order = $this->placeOrder();
        $this->approveAsSupplier($order);

        $this->actingAs($this->staff)->patch(route('purchases.receive', $order))->assertSessionHas('success');

        $this->assertSame('received', $order->fresh()->status);
        $this->assertSame('15.00', $this->chicken->fresh()->quantity);
    }

    public function test_a_rejected_order_that_is_revised_and_approved_can_be_received(): void
    {
        $order = $this->placeOrder();
        $this->rejectAsSupplier($order, 'Only 8 kg available');

        // Staff revise it: it goes back to the supplier and still cannot be received
        $this->actingAs($this->staff)->putFromEditForm($order, [
            'supplier_id' => $this->supplier->id,
            'items' => [['id' => $order->items->sole()->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '8']],
        ])->assertSessionHasNoErrors();

        $this->assertSame('pending', $order->fresh()->approval_status);
        $this->patch(route('purchases.receive', $order))->assertSessionHas('error');
        $this->assertSame('5.00', $this->chicken->fresh()->quantity);

        $this->approveAsSupplier($order);

        $this->actingAs($this->staff)->patch(route('purchases.receive', $order))->assertSessionHas('success');
        $this->assertSame('received', $order->fresh()->status);
        $this->assertSame('approved', $order->fresh()->approval_status);
        $this->assertSame('13.00', $this->chicken->fresh()->quantity);   // 5 + 8
    }

    // ---------- Legacy orders and bypass attempts ----------

    public function test_legacy_orders_without_an_approval_record_can_still_be_ordered_and_received(): void
    {
        $legacy = $this->order(['approval_status' => null]);

        $this->actingAs($this->staff)->patch(route('purchases.ordered', $legacy))->assertSessionHas('success');
        $this->patch(route('purchases.receive', $legacy))->assertSessionHas('success');

        $legacy->refresh();
        $this->assertSame('received', $legacy->status);
        $this->assertNull($legacy->approval_status);
        $this->assertSame('15.00', $this->chicken->fresh()->quantity);
    }

    public function test_new_orders_always_wait_for_the_supplier_whatever_the_form_sends(): void
    {
        foreach ([null, '', 'approved'] as $attempt) {
            $this->actingAs($this->staff)->post(route('purchases.store'), [
                'supplier_id' => $this->supplier->id,
                'items' => [['inventory_item_id' => $this->chicken->id, 'quantity' => '1']],
                'approval_status' => $attempt,
                'approval_responded_at' => now()->toDateTimeString(),
                'status' => 'received',
            ])->assertSessionHasNoErrors();
        }

        $orders = Purchase::all();
        $this->assertCount(3, $orders);
        $this->assertSame(['pending'], $orders->pluck('approval_status')->unique()->values()->all());
        $this->assertSame(['pending'], $orders->pluck('status')->unique()->values()->all());
        $this->assertTrue($orders->every(fn (Purchase $order) => $order->approval_responded_at === null));

        foreach ($orders as $order) {
            $this->patch(route('purchases.receive', $order))->assertSessionHas('error');
        }

        $this->assertSame('5.00', $this->chicken->fresh()->quantity);
    }

    // ---------- Supplier portal account required for new orders ----------

    public function test_new_orders_need_a_supplier_with_an_active_portal_account(): void
    {
        $message = 'The selected supplier has no active supplier portal account, so they cannot approve this order. Ask an administrator to create or enable their account first.';

        $noAccount = Supplier::create(['name' => 'No Portal Ltd']);
        $disabled = Supplier::create(['name' => 'Disabled Portal Ltd']);
        $this->supplierPortalAccount($disabled, active: false);

        foreach ([$noAccount, $disabled] as $supplier) {
            $this->actingAs($this->staff)->post(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'items' => [['inventory_item_id' => $this->chicken->id, 'quantity' => '2']],
            ])->assertSessionHasErrors(['supplier_id' => $message]);
        }

        $this->assertSame(0, Purchase::count());

        // Moving an order to a supplier who cannot approve it is refused too
        $order = $this->placeOrder();

        $this->putFromEditForm($order, [
            'supplier_id' => $noAccount->id,
            'items' => [['id' => $order->items->sole()->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '10']],
        ])->assertSessionHasErrors(['supplier_id' => $message]);

        $this->assertSame($this->supplier->id, $order->fresh()->supplier_id);

        // An existing order of a supplier without an account is left as it is
        // and can still be edited while it stays with that supplier
        $existing = $this->order(['supplier_id' => $noAccount->id, 'approval_status' => null]);

        $this->putFromEditForm($existing, [
            'supplier_id' => $noAccount->id,
            'notes' => 'Call before delivery',
            'items' => [['id' => $existing->items->sole()->id, 'inventory_item_id' => $this->chicken->id, 'quantity' => '10']],
        ])->assertSessionHasNoErrors();

        $this->assertSame('Call before delivery', $existing->fresh()->notes);
        $this->assertSame($noAccount->id, $existing->fresh()->supplier_id);
    }
}
