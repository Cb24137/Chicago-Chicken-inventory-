<?php

namespace Tests\Feature\Purchasing;

use App\Models\ActivityLog;
use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Purchasing\SupplierApproval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\CreatesPurchaseOrders;
use Tests\Concerns\ReadsOrderVersions;
use Tests\TestCase;

class SupplierPortalTest extends TestCase
{
    use CreatesPurchaseOrders;
    use ReadsOrderVersions;
    use RefreshDatabase;

    private User $admin;
    private User $staff;
    private Supplier $freshFarm;
    private Supplier $drinksCo;
    private User $freshFarmUser;
    private User $drinksCoUser;
    private InventoryItem $wings;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'name' => 'Admin Aina']);
        $this->staff = User::factory()->create(['role' => 'staff', 'name' => 'Staff Sam']);
        $this->wings = InventoryItem::create(['item_name' => 'Chicken wings', 'category' => 'Food', 'unit' => 'kg', 'quantity' => 30, 'minimum_stock' => 5, 'unit_price' => 7]);

        $this->freshFarm = Supplier::create(['name' => 'Fresh Farm', 'email' => 'orders@freshfarm.test', 'phone' => '011-1111', 'products_supplied' => 'Chicken']);
        $this->drinksCo = Supplier::create(['name' => 'Drinks Co', 'email' => 'sales@drinks.test']);

        $this->freshFarmUser = $this->supplierAccount($this->freshFarm, 'farm@supplier.test');
        $this->drinksCoUser = $this->supplierAccount($this->drinksCo, 'drinks@supplier.test');
    }

    private function supplierAccount(Supplier $supplier, string $email, bool $active = true): User
    {
        $user = User::factory()->create(['name' => $supplier->name . ' contact', 'email' => $email]);
        $user->forceFill(['role' => 'supplier', 'supplier_id' => $supplier->id, 'is_active' => $active])->save();

        return $user->fresh();
    }

    private function order(Supplier $supplier, array $overrides = []): Purchase
    {
        return $this->orderWithItem(array_merge([
            'supplier_id' => $supplier->id,
            'item_name' => 'Chicken breast',
            'quantity' => 10,
            'unit' => 'kg',
            'unit_price' => 8.50,
            'total_cost' => 85,
            'purchase_date' => '2026-10-15',
            'status' => 'pending',
        ], $overrides));
    }

    // The user's notification with this title (several can share a timestamp)
    private function notificationTitled(User $user, string $title): string
    {
        return $user->notifications()->where('data->title', $title)->sole()->data['message'];
    }

    // The staff purchase order form: 20 kg of chicken wings
    private function orderForm(array $overrides = []): array
    {
        return array_merge([
            'supplier_id' => $this->freshFarm->id,
            'notes' => 'Deliver before 9am',
            'items' => [['inventory_item_id' => $this->wings->id, 'quantity' => '20']],
        ], $overrides);
    }

    // Edit form values for an order made with order(): its one line as it is,
    // with an optional new quantity
    private function editForm(Purchase $order, array $overrides = [], ?string $quantity = null): array
    {
        $line = $order->items->first();

        return array_merge([
            'supplier_id' => $order->supplier_id,
            'notes' => $order->notes,
            'items' => [[
                'id' => $line->id,
                'inventory_item_id' => $line->inventory_item_id ?? '',
                'quantity' => $quantity ?? (string) (float) $line->quantity,
            ]],
        ], $overrides);
    }

    // ---------- Login and dashboards ----------

    public function test_each_role_is_sent_to_its_own_dashboard_after_login(): void
    {
        $this->post('/login', ['email' => $this->admin->email, 'password' => 'password'])->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk()->assertViewIs('dashboard.admin');
        $this->post(route('logout'));

        $this->post('/login', ['email' => $this->staff->email, 'password' => 'password'])->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk()->assertViewIs('dashboard.staff');
        $this->post(route('logout'));

        $this->post('/login', ['email' => 'farm@supplier.test', 'password' => 'password'])
            ->assertRedirect(route('supplier.dashboard'));
        $this->assertAuthenticatedAs($this->freshFarmUser);
        $this->get(route('supplier.dashboard'))->assertOk()->assertViewIs('supplier-portal.dashboard')
            ->assertSee('Supplier Dashboard')
            ->assertSee('Fresh Farm contact')
            ->assertSee('ccc-role-badge', false)
            ->assertSee('Supplier');

        // The shared /dashboard link also leads suppliers to their own dashboard
        $this->get('/dashboard')->assertRedirect(route('supplier.dashboard'));
        $this->get('/')->assertRedirect(route('supplier.dashboard'));
    }

    public function test_suppliers_are_not_sent_back_to_staff_pages_after_login(): void
    {
        $this->get('/purchases')->assertRedirect(route('login'));

        $this->post('/login', ['email' => 'farm@supplier.test', 'password' => 'password'])
            ->assertRedirect(route('supplier.dashboard'));

        $this->post(route('logout'));
        $this->get(route('supplier.orders.history'))->assertRedirect(route('login'));

        $this->post('/login', ['email' => 'farm@supplier.test', 'password' => 'password'])
            ->assertRedirect(route('supplier.orders.history'));
    }

    public function test_disabled_accounts_cannot_sign_in_and_are_signed_out(): void
    {
        $disabled = $this->supplierAccount(Supplier::create(['name' => 'Old Supplier']), 'old@supplier.test', active: false);

        $this->post('/login', ['email' => 'old@supplier.test', 'password' => 'password'])
            ->assertSessionHasErrors(['email' => 'This account has been disabled. Please contact the administrator.']);
        $this->assertGuest();

        // Disabled while signed in: signed out on the next request
        $this->actingAs($this->freshFarmUser)->get(route('supplier.dashboard'))->assertOk();
        $this->freshFarmUser->forceFill(['is_active' => false])->save();

        $this->get(route('supplier.dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertNotNull($disabled);
    }

    public function test_supplier_sidebar_shows_only_supplier_pages(): void
    {
        $this->order($this->freshFarm);

        $this->actingAs($this->freshFarmUser)
            ->get(route('supplier.dashboard'))
            ->assertOk()
            ->assertSeeInOrder(['Overview', 'Dashboard', 'Purchase Management', 'Pending Orders', 'Order History', 'Account', 'My Profile', 'Notifications'])
            ->assertSee(route('supplier.orders.pending'), false)
            ->assertDontSee('Staff Management')
            ->assertDontSee(route('inventory.index'), false)
            ->assertDontSee(route('reports.index'), false)
            ->assertDontSee(route('suppliers.index'), false)
            ->assertDontSee(route('purchases.index'), false);
    }

    // ---------- Access control ----------

    public function test_suppliers_cannot_open_internal_modules_or_admin_pages(): void
    {
        $order = $this->order($this->freshFarm);
        $item = InventoryItem::create(['item_name' => 'Rice', 'category' => 'Food', 'unit' => 'kg', 'quantity' => 5, 'minimum_stock' => 1, 'unit_price' => 3]);

        $this->actingAs($this->freshFarmUser);

        foreach (['/inventory', '/suppliers', '/purchases', '/purchases/' . $order->id, '/purchases/' . $order->id . '/edit',
            '/storage-locations', '/waste-expiry', '/reports', '/reports/inventory', '/inventory/' . $item->id . '/edit',
            '/inventory/' . $item->id, '/suppliers/' . $this->freshFarm->id] as $url) {
            $this->get($url)->assertRedirect(route('supplier.dashboard'));
        }

        foreach (['/admin/staff', '/admin/supplier-accounts', '/admin/supplier-approvals'] as $url) {
            $this->get($url)->assertForbidden();
        }

        // Writes are refused outright
        $this->put(route('purchases.update', $order), $this->editForm($order, [], '99'))->assertForbidden();
        $this->delete(route('purchases.destroy', $order))->assertForbidden();
        $this->patch(route('purchases.receive', $order))->assertForbidden();
        $this->post(route('purchases.store'), $this->orderForm())->assertForbidden();
        $this->delete('/inventory/' . $item->id)->assertForbidden();

        $order->refresh();
        $this->assertSame('10.00', $order->items->first()->quantity);
        $this->assertSame('85.00', $order->total_cost);
        $this->assertSame('pending', $order->status);
        $this->assertSame(1, Purchase::count());
        $this->assertNotNull(InventoryItem::find($item->id));
    }

    public function test_staff_and_admins_cannot_use_the_supplier_portal(): void
    {
        $order = $this->order($this->freshFarm);

        foreach ([$this->staff, $this->admin] as $user) {
            $this->actingAs($user)->get(route('supplier.dashboard'))->assertForbidden();
            $this->actingAs($user)->get(route('supplier.orders.show', $order))->assertForbidden();
            $this->actingAs($user)->patch(route('supplier.orders.approve', $order))->assertForbidden();
            $this->actingAs($user)->patch(route('supplier.orders.reject', $order), ['rejection_reason' => 'Staff should not do this'])->assertForbidden();
        }

        $this->assertSame('pending', $order->fresh()->approval_status);
    }

    public function test_suppliers_cannot_see_or_answer_another_suppliers_orders(): void
    {
        $drinksOrder = $this->order($this->drinksCo, ['item_name' => 'Cola syrup', 'unit' => 'bottles']);

        $this->actingAs($this->freshFarmUser);

        $this->get(route('supplier.orders.show', $drinksOrder))->assertNotFound();
        $this->patch(route('supplier.orders.approve', $drinksOrder))->assertNotFound();
        $this->patch(route('supplier.orders.reject', $drinksOrder), ['rejection_reason' => 'Not my order at all'])->assertNotFound();

        $this->get(route('supplier.dashboard'))->assertDontSee('Cola syrup')->assertDontSee($drinksOrder->po_number);
        $this->get(route('supplier.orders.pending'))->assertDontSee($drinksOrder->po_number);
        $this->get(route('supplier.orders.history', ['search' => $drinksOrder->po_number]))->assertDontSee('Cola syrup');

        $this->assertSame('pending', $drinksOrder->fresh()->approval_status);
    }

    public function test_an_unlinked_supplier_account_cannot_see_orders(): void
    {
        $unlinked = User::factory()->create();
        $unlinked->forceFill(['role' => 'supplier'])->save();

        $this->actingAs($unlinked->fresh())->get(route('supplier.dashboard'))->assertForbidden();
    }

    // ---------- Staff create an order, the supplier answers ----------

    public function test_a_new_order_waits_for_the_selected_supplier_and_notifies_only_them(): void
    {
        $rice = InventoryItem::create(['item_name' => 'Rice', 'category' => 'Food', 'unit' => 'kg', 'quantity' => 40, 'minimum_stock' => 5, 'unit_price' => 3.40]);

        $this->actingAs($this->staff)
            ->post(route('purchases.store'), $this->orderForm([
                'approval_status' => 'approved',
                'items' => [
                    ['inventory_item_id' => $this->wings->id, 'quantity' => '20'],
                    ['inventory_item_id' => $rice->id, 'quantity' => '5'],
                ],
            ]))
            ->assertRedirect(route('purchases.index'));

        $order = Purchase::with('items')->sole();

        // Staff cannot approve on the supplier's behalf, even by posting the field
        $this->assertSame('pending', $order->approval_status);
        $this->assertSame('pending', $order->status);
        $this->assertSame(['Chicken wings', 'Rice'], $order->items->pluck('item_name')->all());
        $this->assertSame('157.00', $order->total_cost);    // 20 × 7.00 + 5 × 3.40
        $this->assertNull($order->approval_responded_at);

        // The supplier is told about the whole order
        $notification = $this->freshFarmUser->notifications()->sole();
        $this->assertSame(
            "New Purchase Order {$order->po_number} is waiting for your response. Chicken wings 20 kg, Rice 5 kg, total RM 157.00.",
            $notification->data['message']
        );
        $this->assertSame(route('supplier.orders.show', $order, false), $notification->data['url']);
        $this->assertSame(0, $this->drinksCoUser->notifications()->count());

        // The supplier dashboard lists every item of the order and its grand total
        $this->actingAs($this->freshFarmUser)
            ->get(route('supplier.dashboard'))
            ->assertOk()
            ->assertSee('Pending Purchase Orders')
            ->assertSee($order->po_number)
            ->assertSeeInOrder(['Chicken wings', '20 kg', 'RM 7.00', 'Rice', '5 kg', 'RM 3.40', '157.00']);

        $this->get(route('supplier.orders.show', $order))
            ->assertSeeInOrder(['Ordered items', 'Chicken wings', '140.00', 'Rice', '17.00', 'Grand total', 'RM 157.00']);

        $this->actingAs($this->drinksCoUser)->get(route('supplier.dashboard'))->assertDontSee($order->po_number);
    }

    public function test_supplier_approves_an_order(): void
    {
        // Suppliers answer orders that have not been placed yet
        $order = $this->order($this->freshFarm, ['status' => 'pending']);

        $this->actingAs($this->freshFarmUser)
            ->from(route('supplier.dashboard'))
            ->patch(route('supplier.orders.approve', $order), $this->supplierDecision($order))
            ->assertRedirect(route('supplier.dashboard'))
            ->assertSessionHas('success', "Purchase Order {$order->po_number} approved. Chicago Chicken City has been notified.");

        $order->refresh();
        $this->assertSame('approved', $order->approval_status);
        $this->assertNotNull($order->approval_responded_at);
        $this->assertSame($this->freshFarmUser->id, $order->approval_responded_by);
        $this->assertNull($order->rejection_reason);

        // Approval is not delivery: fulfilment and stock are untouched
        $this->assertSame('pending', $order->status);
        $this->assertNull($order->received_at);

        foreach ([$this->staff, $this->admin] as $user) {
            $this->assertSame(
                "Purchase Order {$order->po_number} has been approved by the supplier (Fresh Farm).",
                $this->notificationTitled($user, 'Order approved by supplier')
            );
        }
        $this->assertSame(0, $this->drinksCoUser->notifications()->count());

        $this->assertDatabaseHas('activity_logs', ['action' => 'approved', 'user_id' => $this->freshFarmUser->id, 'subject_id' => $order->id]);

        // Gone from the pending list, counted as approved
        $response = $this->actingAs($this->freshFarmUser)->get(route('supplier.dashboard'));
        $this->assertSame(['total' => 1, 'pending' => 0, 'approved' => 1, 'rejected' => 0], $response->viewData('stats'));
        $this->assertTrue($response->viewData('pendingOrders')->isEmpty());

        $this->actingAs($this->staff)->get(route('purchases.show', $order))
            ->assertSee('Approved by Fresh Farm contact');
    }

    public function test_supplier_rejects_an_order_with_a_reason(): void
    {
        $order = $this->order($this->freshFarm);

        $this->actingAs($this->freshFarmUser)
            ->from(route('supplier.orders.pending'))
            ->patch(route('supplier.orders.reject', $order), $this->supplierDecision($order, ['rejection_reason' => '  Out of stock until 25 October.  ']))
            ->assertRedirect(route('supplier.orders.pending'));

        $order->refresh();
        $this->assertSame('rejected', $order->approval_status);
        $this->assertSame('Out of stock until 25 October.', $order->rejection_reason);
        $this->assertNotNull($order->approval_responded_at);
        $this->assertSame('pending', $order->status);

        $message = $this->staff->notifications()->sole()->data['message'];
        $this->assertSame("Purchase Order {$order->po_number} has been rejected by the supplier (Fresh Farm). Reason: Out of stock until 25 October.", $message);

        // Staff see the decision and the reason
        $this->actingAs($this->staff)->get(route('purchases.index'))
            ->assertSee('Supplier Approval')
            ->assertSee('Rejected')
            ->assertSee('Out of stock until 25 October.');
        $this->actingAs($this->staff)->get(route('purchases.show', $order))
            ->assertSee('Rejection reason:')
            ->assertSee('Out of stock until 25 October.')
            ->assertSee('Revise and resubmit');

        $this->assertSame(['total' => 1, 'pending' => 0, 'approved' => 0, 'rejected' => 1], $this->freshFarm->approvalStats());
    }

    public function test_a_rejection_needs_a_reason(): void
    {
        $order = $this->order($this->freshFarm);

        $this->actingAs($this->freshFarmUser)
            ->patch(route('supplier.orders.reject', $order), ['rejection_reason' => ' '])
            ->assertRedirect(route('supplier.orders.show', $order) . '#respond')
            ->assertSessionHasErrors(['rejection_reason' => 'Please give a reason for rejecting this order.']);

        $this->patch(route('supplier.orders.reject', $order), ['rejection_reason' => 'no'])
            ->assertSessionHasErrors('rejection_reason');

        $this->assertSame('pending', $order->fresh()->approval_status);

        // The order page re-opens the reject dialog with the error
        $this->get(route('supplier.orders.show', $order))->assertSee('data-open-on-load', false);
    }

    public function test_a_decision_is_final_and_only_recorded_once(): void
    {
        $order = $this->order($this->freshFarm);

        $this->actingAs($this->freshFarmUser)->patch(route('supplier.orders.reject', $order), $this->supplierDecision($order, ['rejection_reason' => 'Price has gone up']));

        $this->from(route('supplier.orders.show', $order))
            ->patch(route('supplier.orders.approve', $order))
            ->assertRedirect(route('supplier.orders.show', $order))
            ->assertSessionHas('error', "{$order->po_number} has already been rejected. A decision cannot be changed.");

        $this->patch(route('supplier.orders.reject', $order), ['rejection_reason' => 'Changed my reason']);

        $order->refresh();
        $this->assertSame('rejected', $order->approval_status);
        $this->assertSame('Price has gone up', $order->rejection_reason);
        $this->assertSame(1, $this->staff->notifications()->count());
        $this->assertSame(1, ActivityLog::where('action', 'rejected')->count());
    }

    public function test_simultaneous_approve_and_reject_record_only_one_decision(): void
    {
        $order = $this->order($this->freshFarm);
        $approval = app(SupplierApproval::class);

        // Two requests that both loaded the order while it was still pending
        $first = Purchase::find($order->id);
        $second = Purchase::find($order->id);

        $this->actingAs($this->freshFarmUser);
        $version = $this->supplierPageVersion($order);   // both pages showed the same version
        $this->assertSame(SupplierApproval::DECIDED, $approval->decide($first, $this->freshFarmUser, 'approved', $version));
        $this->assertSame(SupplierApproval::NOT_WAITING, $approval->decide($second, $this->freshFarmUser, 'rejected', $version, 'Too late'));

        $order->refresh();
        $this->assertSame('approved', $order->approval_status);
        $this->assertNull($order->rejection_reason);
        $this->assertSame(1, $this->staff->notifications()->count());
    }

    public function test_cancelled_orders_need_no_answer_and_the_supplier_is_told(): void
    {
        $this->actingAs($this->staff)->post(route('purchases.store'), $this->orderForm());
        $order = Purchase::sole();

        $this->patch(route('purchases.cancel', $order))->assertSessionHas('success');

        $this->assertSame(
            "Purchase Order {$order->po_number} has been cancelled by Chicago Chicken City. No response is needed.",
            $this->notificationTitled($this->freshFarmUser, 'Purchase order cancelled')
        );

        $this->actingAs($this->freshFarmUser)
            ->from(route('supplier.orders.show', $order))
            ->patch(route('supplier.orders.approve', $order))
            ->assertSessionHas('error', "{$order->po_number} was cancelled by Chicago Chicken City, so no response is needed.");

        $this->assertSame(0, $this->freshFarm->approvalStats()['pending']);
        $this->get(route('supplier.orders.show', $order))->assertSee('No response needed');
    }

    // ---------- Staff edits after the supplier's answer ----------

    public function test_approved_terms_are_locked_but_other_details_can_change(): void
    {
        $order = $this->order($this->freshFarm, ['status' => 'pending']);
        $this->actingAs($this->freshFarmUser)->patch(route('supplier.orders.approve', $order), $this->supplierDecision($order));

        $form = $this->actingAs($this->staff)->get(route('purchases.edit', $order))
            ->assertSee('Approved by the supplier')
            ->getContent();

        // The supplier is locked and the items are shown read-only
        $this->assertMatchesRegularExpression('/id="supplier_id"[^>]*\sdisabled/', $form);
        $this->assertStringNotContainsString('name="items[', $form);
        $this->assertStringContainsString('These items can no longer be changed.', $form);

        $this->putFromEditForm($order, [
            'supplier_id' => $this->drinksCo->id,
            'notes' => 'Gate B please',
            'items' => [['inventory_item_id' => $this->wings->id, 'quantity' => '99']],
        ])->assertRedirect(route('purchases.show', $order));

        $order->refresh();
        $this->assertSame($this->freshFarm->id, $order->supplier_id);
        $this->assertSame(['Chicken breast'], $order->items->pluck('item_name')->all());
        $this->assertSame('10.00', $order->items->first()->quantity);
        $this->assertSame('8.50', $order->items->first()->unit_price);
        $this->assertSame('85.00', $order->total_cost);
        $this->assertSame('Gate B please', $order->notes);
        $this->assertSame('approved', $order->approval_status);
    }

    public function test_revising_a_rejected_order_sends_it_back_to_the_supplier(): void
    {
        $order = $this->order($this->freshFarm);
        $this->actingAs($this->freshFarmUser)->patch(route('supplier.orders.reject', $order), $this->supplierDecision($order, ['rejection_reason' => 'Price is now RM 9.00']));

        $this->actingAs($this->staff)
            ->putFromEditForm($order, $this->editForm($order, [], '12'))
            ->assertRedirect(route('purchases.show', $order))
            ->assertSessionHas('success', "Purchase order {$order->po_number} updated and sent back to Fresh Farm for approval.");

        $order->refresh();
        $this->assertSame('pending', $order->approval_status);
        $this->assertNull($order->rejection_reason);
        $this->assertNull($order->approval_responded_at);
        $this->assertNull($order->approval_responded_by);
        $this->assertSame('102.00', $order->total_cost);   // 12 × the recorded RM 8.50

        $this->assertSame(
            "Purchase Order {$order->po_number} was revised and is waiting for your response again. Chicken breast 12 kg, total RM 102.00.",
            $this->notificationTitled($this->freshFarmUser, 'Purchase order revised')
        );

        // The earlier rejection stays in the activity log
        $this->assertTrue(ActivityLog::where('action', 'rejected')->where('description', 'like', '%Price is now RM 9.00%')->exists());

        // And the supplier can answer again
        $this->actingAs($this->freshFarmUser)->patch(route('supplier.orders.approve', $order), $this->supplierDecision($order));
        $this->assertSame('approved', $order->fresh()->approval_status);
    }

    public function test_a_rejected_order_cannot_be_ordered_or_received(): void
    {
        $item = InventoryItem::create(['item_name' => 'Chicken', 'category' => 'Food', 'unit' => 'kg', 'quantity' => 5, 'minimum_stock' => 1, 'unit_price' => 8]);
        $order = $this->order($this->freshFarm, ['inventory_item_id' => $item->id]);
        $this->actingAs($this->freshFarmUser)->patch(route('supplier.orders.reject', $order), $this->supplierDecision($order, ['rejection_reason' => 'Cannot deliver this week']));

        $this->actingAs($this->staff)
            ->from(route('purchases.show', $order))
            ->patch(route('purchases.receive', $order))
            ->assertSessionHas('error', "{$order->po_number} was rejected by the supplier. Revise and resubmit it, or cancel it, instead of receiving it.");

        $this->patch(route('purchases.ordered', $order))
            ->assertSessionHas('error', "{$order->po_number} was rejected by the supplier. Revise and resubmit it, or cancel it.");

        // Editing without changing anything does not resubmit it, or change its status
        $this->putFromEditForm($order, $this->editForm($order, ['status' => 'received']))->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame('pending', $order->status);
        $this->assertSame('rejected', $order->approval_status);
        $this->assertNull($order->stock_added_at);
        $this->assertSame('5.00', $item->fresh()->quantity);

        $this->get(route('purchases.show', $order))->assertDontSee('Mark as Ordered')->assertDontSee('id="receive_unit_price"', false);

        // Cancelling a rejected order is fine
        $this->patch(route('purchases.cancel', $order))->assertSessionHas('success');
        $this->assertSame('cancelled', $order->fresh()->status);
    }

    // QA-02B: an order waiting for the supplier cannot be received until the
    // supplier approves it (previously it could, see QA02BSupplierApprovalRequiredTest)
    public function test_orders_waiting_for_approval_are_received_only_after_the_supplier_approves(): void
    {
        $item = InventoryItem::create(['item_name' => 'Chicken', 'category' => 'Food', 'unit' => 'kg', 'quantity' => 5, 'minimum_stock' => 1, 'unit_price' => 8]);
        $order = $this->order($this->freshFarm, ['inventory_item_id' => $item->id, 'status' => 'pending']);

        $this->actingAs($this->staff)->patch(route('purchases.receive', $order), ['unit_price' => '8.50'])
            ->assertSessionHas('error', "{$order->po_number} is waiting for Fresh Farm to approve it. It can be received once the supplier approves it.");

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame('5.00', $item->fresh()->quantity);
        $this->assertSame('pending', $order->fresh()->approval_status);

        $this->actingAs($this->freshFarmUser)->patch(route('supplier.orders.approve', $order), $this->supplierDecision($order))->assertSessionHas('success');

        $this->actingAs($this->staff)->patch(route('purchases.receive', $order), ['unit_price' => '8.50'])->assertSessionHas('success');

        $this->assertSame('received', $order->fresh()->status);
        $this->assertSame('15.00', $item->fresh()->quantity);
        $this->assertSame('approved', $order->fresh()->approval_status);
    }

    // ---------- Supplier pages ----------

    public function test_dashboard_statistics_come_from_the_database(): void
    {
        $this->order($this->freshFarm);
        $this->order($this->freshFarm);
        $approved = $this->order($this->freshFarm);
        $rejected = $this->order($this->freshFarm);
        $this->order($this->freshFarm, ['status' => 'cancelled']);
        $legacy = $this->order($this->freshFarm, ['status' => 'received']);
        $legacy->forceFill(['approval_status' => null])->saveQuietly();
        $this->order($this->drinksCo);

        $this->actingAs($this->freshFarmUser);
        $this->patch(route('supplier.orders.approve', $approved), $this->supplierDecision($approved));
        $this->patch(route('supplier.orders.reject', $rejected), $this->supplierDecision($rejected, ['rejection_reason' => 'No stock left']));

        $response = $this->get(route('supplier.dashboard'))->assertOk();

        $this->assertSame(['total' => 6, 'pending' => 2, 'approved' => 1, 'rejected' => 1], $response->viewData('stats'));
        $this->assertCount(2, $response->viewData('pendingOrders'));
        $response->assertSeeInOrder(['Total purchase orders', '6', 'Pending orders', '2', 'Approved orders', '1', 'Rejected orders', '1']);

        $this->get(route('supplier.orders.pending'))->assertOk()->assertViewHas('orders', fn ($orders) => $orders->total() === 2);
        $this->get(route('supplier.orders.show', $legacy))->assertSee('placed before supplier approval was introduced');
    }

    public function test_order_history_can_be_searched_and_filtered(): void
    {
        $september = $this->order($this->freshFarm, ['item_name' => 'Frozen nuggets', 'purchase_date' => '2026-09-10']);
        $october = $this->order($this->freshFarm, ['item_name' => 'Chicken thighs', 'purchase_date' => '2026-10-10']);
        $this->actingAs($this->freshFarmUser)->patch(route('supplier.orders.approve', $october), $this->supplierDecision($october));

        $names = fn (array $query) => $this->get(route('supplier.orders.history', $query))
            ->viewData('orders')->getCollection()->map->itemNames()->all();

        $this->assertSame(['Chicken thighs', 'Frozen nuggets'], $names([]));
        $this->assertSame(['Frozen nuggets'], $names(['search' => $september->po_number]));
        $this->assertSame(['Chicken thighs'], $names(['approval' => 'approved']));
        $this->assertSame(['Frozen nuggets'], $names(['approval' => 'pending']));
        $this->assertSame([], $names(['approval' => 'rejected']));
        $this->assertSame(['Frozen nuggets'], $names(['from' => '2026-09-01', 'to' => '2026-09-30']));
        $this->assertSame(['Chicken thighs', 'Frozen nuggets'], $names(['approval' => 'nonsense', 'from' => '2026-02-31']));

        $this->get(route('supplier.orders.show', $october))
            ->assertOk()
            ->assertSee($october->po_number)
            ->assertSee('Chicken thighs')
            ->assertSeeInOrder(['Unit price (RM)', '8.50', 'Grand total', 'RM 85.00'])
            ->assertSee('10 Oct 2026')
            ->assertSee('Approved')
            ->assertDontSee('data-decision="approve"', false);
    }

    public function test_supplier_profile_shows_company_details_and_allows_contact_and_password_changes(): void
    {
        $this->actingAs($this->freshFarmUser)
            ->get(route('supplier.profile'))
            ->assertOk()
            ->assertSee('Fresh Farm')
            ->assertSee('orders@freshfarm.test')
            ->assertSee('011-1111')
            ->assertSee('Chicken')
            ->assertSee('farm@supplier.test');

        // Only phone and address can be changed here
        $this->patch(route('supplier.profile.contact'), [
            'phone' => '012-3456789',
            'address' => 'Lot 5, Kuantan',
            'name' => 'Renamed Supplier',
            'email' => 'hijack@test.com',
            'products_supplied' => 'Everything',
        ])->assertRedirect(route('supplier.profile'));

        $this->freshFarm->refresh();
        $this->assertSame('012-3456789', $this->freshFarm->phone);
        $this->assertSame('Lot 5, Kuantan', $this->freshFarm->address);
        $this->assertSame('Fresh Farm', $this->freshFarm->name);
        $this->assertSame('orders@freshfarm.test', $this->freshFarm->email);
        $this->assertSame('Chicken', $this->freshFarm->products_supplied);

        $this->put(route('supplier.profile.password'), [
            'current_password' => 'wrong-password',
            'password' => 'new-secure-pass',
            'password_confirmation' => 'new-secure-pass',
        ])->assertSessionHasErrorsIn('password', ['current_password']);

        $this->put(route('supplier.profile.password'), [
            'current_password' => 'password',
            'password' => 'new-secure-pass',
            'password_confirmation' => 'new-secure-pass',
        ])->assertRedirect(route('supplier.profile'))->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('new-secure-pass', $this->freshFarmUser->fresh()->password));
    }

    public function test_suppliers_only_get_purchase_order_notifications(): void
    {
        InventoryItem::create(['item_name' => 'Oil', 'category' => 'Food', 'unit' => 'litre', 'quantity' => 0, 'minimum_stock' => 2, 'unit_price' => 5]);

        $this->assertSame(0, $this->freshFarmUser->notifications()->count());
        $this->assertGreaterThan(0, $this->staff->notifications()->count());

        $this->actingAs($this->freshFarmUser)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertViewHas('categories', ['purchase' => 'Purchase orders'])
            ->assertDontSee('Low or out of stock');
    }

    // ---------- Admin ----------

    public function test_admin_creates_links_and_disables_supplier_accounts(): void
    {
        $vegetables = Supplier::create(['name' => 'Green Veg']);

        $this->actingAs($this->admin)
            ->get(route('admin.supplier-accounts.index'))
            ->assertOk()
            ->assertSee('Fresh Farm contact')
            ->assertSee('farm@supplier.test');

        $this->post(route('admin.supplier-accounts.store'), [
            'name' => 'Vera Green',
            'email' => 'vera@greenveg.test',
            'supplier_id' => $vegetables->id,
            'password' => 'veggies-2026',
            'password_confirmation' => 'veggies-2026',
            'role' => 'admin',
        ])->assertRedirect(route('admin.supplier-accounts.index'));

        $vera = User::where('email', 'vera@greenveg.test')->sole();
        $this->assertSame('supplier', $vera->role);
        $this->assertSame($vegetables->id, $vera->supplier_id);
        $this->assertTrue($vera->is_active);
        $this->assertTrue(Hash::check('veggies-2026', $vera->password));

        // One account per supplier
        $this->post(route('admin.supplier-accounts.store'), [
            'name' => 'Second Login', 'email' => 'second@greenveg.test', 'supplier_id' => $vegetables->id,
            'password' => 'veggies-2026', 'password_confirmation' => 'veggies-2026',
        ])->assertSessionHasErrors(['supplier_id' => 'This supplier already has a portal account. Each supplier can have only one.']);

        $this->put(route('admin.supplier-accounts.update', $vera), [
            'name' => 'Vera G.', 'email' => 'vera@greenveg.test', 'supplier_id' => $this->freshFarm->id,
        ])->assertSessionHasErrors('supplier_id');

        // Disable, then enable again
        $this->patch(route('admin.supplier-accounts.status', $vera), ['active' => 0])->assertSessionHas('success');
        $this->assertFalse($vera->fresh()->is_active);
        $this->post(route('logout'));
        $this->post('/login', ['email' => 'vera@greenveg.test', 'password' => 'veggies-2026'])->assertSessionHasErrors('email');

        $this->actingAs($this->admin)->patch(route('admin.supplier-accounts.status', $vera), ['active' => 1]);
        $this->assertTrue($vera->fresh()->is_active);

        // Staff accounts are not managed here
        $this->get(route('admin.supplier-accounts.edit', $this->staff))->assertNotFound();
    }

    public function test_staff_cannot_manage_supplier_accounts_or_view_the_approval_monitor(): void
    {
        $this->actingAs($this->staff);

        $this->get(route('admin.supplier-accounts.index'))->assertForbidden();
        $this->get(route('admin.supplier-approvals.index'))->assertForbidden();
        $this->post(route('admin.supplier-accounts.store'), [
            'name' => 'Sneaky', 'email' => 'sneaky@test.com', 'supplier_id' => Supplier::create(['name' => 'X'])->id,
            'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertForbidden();
        $this->patch(route('admin.supplier-accounts.status', $this->freshFarmUser), ['active' => 0])->assertForbidden();

        $this->assertTrue($this->freshFarmUser->fresh()->is_active);
        $this->assertFalse(User::where('email', 'sneaky@test.com')->exists());
    }

    public function test_admin_monitors_pending_approvals_and_supplier_responses(): void
    {
        $waiting = $this->order($this->freshFarm, ['item_name' => 'Waiting item']);
        $rejected = $this->order($this->drinksCo, ['item_name' => 'Rejected item']);
        $noLogin = $this->order(Supplier::create(['name' => 'No Login Ltd']), ['item_name' => 'Nobody can answer']);
        $this->actingAs($this->drinksCoUser)->patch(route('supplier.orders.reject', $rejected), $this->supplierDecision($rejected, ['rejection_reason' => 'Discontinued product']));

        $response = $this->actingAs($this->admin)->get(route('admin.supplier-approvals.index'))->assertOk();
        $this->assertSame(2, $response->viewData('summary')['awaiting']);
        $this->assertSame(1, $response->viewData('summary')['rejected']);
        $this->assertSame(1, $response->viewData('summary')['noAccount']);
        $response->assertSee($waiting->po_number)->assertSee('Discontinued product')->assertSee('No portal account');

        $this->assertSame(['Rejected item'], $this->get(route('admin.supplier-approvals.index', ['approval' => 'rejected']))
            ->viewData('orders')->getCollection()->map->itemNames()->all());
        $this->assertEqualsCanonicalizing(['Waiting item', 'Nobody can answer'], $this->get(route('admin.supplier-approvals.index', ['approval' => 'pending']))
            ->viewData('orders')->getCollection()->map->itemNames()->all());

        $dashboard = $this->get(route('dashboard'))->assertOk()
            ->assertSee('Supplier approvals')
            ->assertSee('Latest supplier responses')
            ->assertSee($noLogin->po_number);
        $this->assertSame(2, $dashboard->viewData('supplierApprovals')['awaiting']);
    }

    public function test_a_supplier_with_a_portal_account_cannot_be_deleted(): void
    {
        $this->actingAs($this->staff)
            ->delete(route('suppliers.destroy', $this->drinksCo))
            ->assertSessionHas('error', 'Cannot delete Drinks Co because it has a supplier portal account. Ask an administrator to remove the link first.');

        $this->assertNotNull(Supplier::find($this->drinksCo->id));
    }
}
