<?php

namespace Tests\Feature\System;

use App\Models\InventoryItem;
use App\Models\StorageAssignment;
use App\Models\StorageLocation;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WasteExpiryRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesPurchaseOrders;
use Tests\TestCase;

// Safety net for the MVC reorganisation: every page opens (or is refused) for
// guests, administrators, staff and suppliers exactly as it does today, and
// every page that opens renders without an error.
//
// Not included: notifications.open (needs the user's own notification id,
// covered by NotificationTest), reports.export (file downloads, covered by
// ReportTest) and the framework's storage/{path} file routes.
class PageAccessMatrixTest extends TestCase
{
    use CreatesPurchaseOrders;
    use RefreshDatabase;

    // Expected result for [guest, admin, staff, supplier]
    private const INTERNAL = ['login', 'ok', 'ok', 'supplier-home'];
    private const ADMIN_ONLY = ['login', 'ok', 'forbidden', 'forbidden'];
    private const SUPPLIER_PORTAL = ['login', 'forbidden', 'forbidden', 'ok'];
    private const EVERY_ROLE = ['login', 'ok', 'ok', 'ok'];

    private const ROLES = ['guest', 'admin', 'staff', 'supplier'];

    private array $users = [];
    private array $pages = [];

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create(['role' => 'staff']);
        $otherStaff = User::factory()->create(['role' => 'staff']);
        $supplier = Supplier::create(['name' => 'Matrix Supplier']);
        $supplierUser = $this->supplierPortalAccount($supplier);

        $item = InventoryItem::create([
            'item_name' => 'Chicken', 'category' => 'Food', 'unit' => 'kg',
            'quantity' => 10, 'minimum_stock' => 2, 'unit_price' => 13,
        ]);
        $order = $this->orderWithItem([
            'supplier_id' => $supplier->id, 'status' => 'pending', 'approval_status' => 'pending',
            'inventory_item_id' => $item->id, 'item_name' => 'Chicken', 'quantity' => 2, 'unit' => 'kg', 'unit_price' => 13,
        ]);
        $location = StorageLocation::create(['name' => 'Freezer A', 'type' => 'Freezer', 'is_active' => true]);
        $assignment = StorageAssignment::create([
            'inventory_item_id' => $item->id, 'storage_location_id' => $location->id, 'quantity' => 4,
        ]);
        // Recorded by the staff member, so both staff and admin may edit it
        $waste = WasteExpiryRecord::forceCreate([
            'item_name' => 'Milk', 'quantity' => 1, 'unit' => 'litre', 'reason' => 'expired', 'record_date' => today(),
            'created_by' => $staff->id,
        ]);

        $this->users = ['admin' => $admin, 'staff' => $staff, 'supplier' => $supplierUser];

        $this->pages = [
            // Shared
            '/' => ['/', ['login', 'dashboard', 'dashboard', 'supplier-home']],
            'login' => [route('login'), ['ok', 'dashboard', 'dashboard', 'dashboard']],
            'up' => ['/up', ['ok', 'ok', 'ok', 'ok']],
            'dashboard' => [route('dashboard'), ['login', 'ok', 'ok', 'supplier-home']],
            'notifications.index' => [route('notifications.index'), self::EVERY_ROLE],

            // Module 1: Food & Beverage Inventory
            'inventory.index' => [route('inventory.index'), self::INTERNAL],
            'inventory.create' => [route('inventory.create'), self::INTERNAL],
            'inventory.show' => [route('inventory.show', $item->id), self::INTERNAL],
            'inventory.edit' => [route('inventory.edit', $item->id), self::INTERNAL],

            // Module 2: Supplier & Purchase Management
            'suppliers.index' => [route('suppliers.index'), self::INTERNAL],
            'suppliers.create' => [route('suppliers.create'), self::INTERNAL],
            'suppliers.show' => [route('suppliers.show', $supplier), self::INTERNAL],
            'suppliers.edit' => [route('suppliers.edit', $supplier), self::INTERNAL],
            'purchases.index' => [route('purchases.index'), self::INTERNAL],
            'purchases.create' => [route('purchases.create'), self::INTERNAL],
            'purchases.show' => [route('purchases.show', $order), self::INTERNAL],
            'purchases.edit' => [route('purchases.edit', $order), self::INTERNAL],
            'supplier.dashboard' => [route('supplier.dashboard'), self::SUPPLIER_PORTAL],
            'supplier.orders.pending' => [route('supplier.orders.pending'), self::SUPPLIER_PORTAL],
            'supplier.orders.history' => [route('supplier.orders.history'), self::SUPPLIER_PORTAL],
            'supplier.orders.show' => [route('supplier.orders.show', $order), self::SUPPLIER_PORTAL],
            'supplier.profile' => [route('supplier.profile'), self::SUPPLIER_PORTAL],
            'admin.supplier-accounts.index' => [route('admin.supplier-accounts.index'), self::ADMIN_ONLY],
            'admin.supplier-accounts.create' => [route('admin.supplier-accounts.create'), self::ADMIN_ONLY],
            'admin.supplier-accounts.edit' => [route('admin.supplier-accounts.edit', $supplierUser), self::ADMIN_ONLY],
            'admin.supplier-approvals.index' => [route('admin.supplier-approvals.index'), self::ADMIN_ONLY],
            'admin.waste-audit.index' => [route('admin.waste-audit.index'), self::ADMIN_ONLY],

            // Module 3: Food Storage & Inventory Location
            'storage-locations.index' => [route('storage-locations.index'), self::INTERNAL],
            'storage-locations.create' => [route('storage-locations.create'), self::INTERNAL],
            'storage-locations.show' => [route('storage-locations.show', $location), self::INTERNAL],
            'storage-locations.edit' => [route('storage-locations.edit', $location), self::INTERNAL],
            'storage.assignments.index' => [route('storage.assignments.index'), self::INTERNAL],
            'storage.assignments.create' => [route('storage.assignments.create'), self::INTERNAL],
            'storage.assignments.edit' => [route('storage.assignments.edit', $assignment), self::INTERNAL],
            'storage.transfers.index' => [route('storage.transfers.index'), self::INTERNAL],
            'storage.transfers.create' => [route('storage.transfers.create'), self::INTERNAL],
            'storage.monitoring.index' => [route('storage.monitoring.index'), self::INTERNAL],
            'storage.temperatures.create' => [route('storage.temperatures.create', $location), self::INTERNAL],
            'storage.activity.index' => [route('storage.activity.index'), self::INTERNAL],

            // Module 4: Waste & Expiry
            'waste-expiry.index' => [route('waste-expiry.index'), self::INTERNAL],
            'waste-expiry.create' => [route('waste-expiry.create'), self::INTERNAL],
            'waste-expiry.show' => [route('waste-expiry.show', $waste), self::INTERNAL],
            'waste-expiry.edit' => [route('waste-expiry.edit', $waste), self::INTERNAL],

            // Reports: staff open the operational reports only
            // (the reports page opens the first report the user may see)
            'reports.index' => [route('reports.index'), ['login', 'first-report', 'first-report', 'supplier-home']],
            'reports.show (inventory)' => [route('reports.show', 'inventory'), self::INTERNAL],
            'reports.show (purchases)' => [route('reports.show', 'purchases'), ['login', 'ok', 'forbidden', 'supplier-home']],

            // Administration
            'admin.check' => [route('admin.check'), self::ADMIN_ONLY],
            'admin.staff.index' => [route('admin.staff.index'), self::ADMIN_ONLY],
            'admin.staff.create' => [route('admin.staff.create'), self::ADMIN_ONLY],
            'admin.staff.edit' => [route('admin.staff.edit', $otherStaff), self::ADMIN_ONLY],
        ];
    }

    public function test_every_page_gives_each_role_the_same_result_as_before(): void
    {
        // Guests first, before anyone signs in
        foreach (self::ROLES as $index => $role) {
            if ($role !== 'guest') {
                $this->actingAs($this->users[$role]);
            }

            foreach ($this->pages as $page => [$url, $expected]) {
                $this->assertOutcome($this->get($url), $expected[$index], "{$page} as {$role}");
            }
        }
    }

    public function test_the_matrix_covers_every_get_page_except_the_documented_ones(): void
    {
        $covered = collect($this->pages)->keys()->map(fn ($page) => explode(' ', $page)[0])->unique();
        $skipped = ['notifications.open', 'reports.export', 'storage.local'];

        $getRoutes = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array('GET', $route->methods(), true))
            ->map(fn ($route) => $route->getName() ?? $route->uri())
            ->reject(fn ($name) => in_array($name, $skipped, true));

        $this->assertSame([], $getRoutes->diff($covered)->values()->all(), 'GET pages missing from the matrix');
    }

    private function assertOutcome(TestResponse $response, string $expected, string $label): void
    {
        $status = $response->getStatusCode();
        $location = $response->headers->get('Location');
        $message = "{$label}: expected {$expected}, got {$status}" . ($location ? " → {$location}" : '');

        match ($expected) {
            'ok' => $this->assertSame(200, $status, $message),
            'forbidden' => $this->assertSame(403, $status, $message),
            'login' => $this->assertSame([302, route('login')], [$status, $location], $message),
            'dashboard' => $this->assertSame([302, route('dashboard')], [$status, $location], $message),
            'supplier-home' => $this->assertSame([302, route('supplier.dashboard')], [$status, $location], $message),
            'first-report' => $this->assertSame([302, route('reports.show', 'inventory')], [$status, $location], $message),
        };
    }
}
