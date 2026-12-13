<?php

namespace Tests\Feature\System;

use App\Http\Middleware\NoCacheMiddleware;
use Illuminate\Routing\Route;
use Tests\TestCase;

// Safety net for the MVC reorganisation: every route keeps its HTTP methods,
// URL, name, middleware and controller action. Controllers may move to other
// namespaces, so only the action's method name is compared, not its class.
// Generated from the route snapshot of 2026-12-10 (91 routes, 88 named).
class RouteContractTest extends TestCase
{
    // 'METHODS uri' => [route name, action method, middleware in order]
    private const ROUTES = [
        'GET /' => [null, 'Closure', ['web']],
        'GET admin/check' => ['admin.check', 'Closure', ['web', 'auth', 'active', NoCacheMiddleware::class, 'admin']],
        'GET admin/staff' => ['admin.staff.index', 'index', ['web', 'auth', 'active', NoCacheMiddleware::class, 'admin']],
        'POST admin/staff' => ['admin.staff.store', 'store', ['web', 'auth', 'active', NoCacheMiddleware::class, 'admin']],
        'GET admin/staff/create' => ['admin.staff.create', 'create', ['web', 'auth', 'active', NoCacheMiddleware::class, 'admin']],
        'DELETE admin/staff/{staff}' => ['admin.staff.destroy', 'destroy', ['web', 'auth', 'active', NoCacheMiddleware::class, 'admin']],
        'PUT admin/staff/{staff}' => ['admin.staff.update', 'update', ['web', 'auth', 'active', NoCacheMiddleware::class, 'admin']],
        'GET admin/staff/{staff}/edit' => ['admin.staff.edit', 'edit', ['web', 'auth', 'active', NoCacheMiddleware::class, 'admin']],
        'GET admin/supplier-accounts' => ['admin.supplier-accounts.index', 'index', ['web', 'auth', 'active', NoCacheMiddleware::class, 'admin']],
        'POST admin/supplier-accounts' => ['admin.supplier-accounts.store', 'store', ['web', 'auth', 'active', NoCacheMiddleware::class, 'admin']],
        'GET admin/supplier-accounts/create' => ['admin.supplier-accounts.create', 'create', ['web', 'auth', 'active', NoCacheMiddleware::class, 'admin']],
        'PUT admin/supplier-accounts/{account}' => ['admin.supplier-accounts.update', 'update', ['web', 'auth', 'active', NoCacheMiddleware::class, 'admin']],
        'GET admin/supplier-accounts/{account}/edit' => ['admin.supplier-accounts.edit', 'edit', ['web', 'auth', 'active', NoCacheMiddleware::class, 'admin']],
        'PATCH admin/supplier-accounts/{account}/status' => ['admin.supplier-accounts.status', 'updateStatus', ['web', 'auth', 'active', NoCacheMiddleware::class, 'admin']],
        'GET admin/supplier-approvals' => ['admin.supplier-approvals.index', 'index', ['web', 'auth', 'active', NoCacheMiddleware::class, 'admin']],
        'GET admin/waste-audit' => ['admin.waste-audit.index', 'index', ['web', 'auth', 'active', NoCacheMiddleware::class, 'admin']],
        'GET dashboard' => ['dashboard', 'index', ['web', 'auth', 'active', NoCacheMiddleware::class]],
        'GET inventory' => ['inventory.index', 'index', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'POST inventory' => ['inventory.store', 'store', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'GET inventory/create' => ['inventory.create', 'create', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'DELETE inventory/{id}' => ['inventory.destroy', 'destroy', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'GET inventory/{id}' => ['inventory.show', 'show', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'PUT inventory/{id}' => ['inventory.update', 'update', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'GET inventory/{id}/edit' => ['inventory.edit', 'edit', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'GET login' => ['login', 'showLoginForm', ['web', 'guest']],
        'POST login' => [null, 'login', ['web', 'guest']],
        'POST logout' => ['logout', 'logout', ['web', 'auth', 'active', NoCacheMiddleware::class]],
        'GET notifications' => ['notifications.index', 'index', ['web', 'auth', 'active', NoCacheMiddleware::class]],
        'POST notifications/read-all' => ['notifications.read-all', 'markAllAsRead', ['web', 'auth', 'active', NoCacheMiddleware::class]],
        'GET notifications/{notification}/open' => ['notifications.open', 'open', ['web', 'auth', 'active', NoCacheMiddleware::class]],
        'PATCH notifications/{notification}/read' => ['notifications.read', 'markAsRead', ['web', 'auth', 'active', NoCacheMiddleware::class]],
        'GET purchases' => ['purchases.index', 'index', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'POST purchases' => ['purchases.store', 'store', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'GET purchases/create' => ['purchases.create', 'create', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'DELETE purchases/{purchase}' => ['purchases.destroy', 'destroy', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'GET purchases/{purchase}' => ['purchases.show', 'show', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'PUT|PATCH purchases/{purchase}' => ['purchases.update', 'update', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'PATCH purchases/{purchase}/cancel' => ['purchases.cancel', 'cancel', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'GET purchases/{purchase}/edit' => ['purchases.edit', 'edit', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'PATCH purchases/{purchase}/expiry' => ['purchases.expiry', 'updateExpiry', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'PATCH purchases/{purchase}/ordered' => ['purchases.ordered', 'markOrdered', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'PATCH purchases/{purchase}/receive' => ['purchases.receive', 'receive', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'GET reports' => ['reports.index', 'index', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'GET reports/{report}' => ['reports.show', 'show', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'GET reports/{report}/export/{format}' => ['reports.export', 'export', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'GET storage-locations' => ['storage-locations.index', 'index', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'POST storage-locations' => ['storage-locations.store', 'store', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'GET storage-locations/create' => ['storage-locations.create', 'create', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'DELETE storage-locations/{storageLocation}' => ['storage-locations.destroy', 'destroy', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'GET storage-locations/{storageLocation}' => ['storage-locations.show', 'show', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'PUT|PATCH storage-locations/{storageLocation}' => ['storage-locations.update', 'update', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'GET storage-locations/{storageLocation}/edit' => ['storage-locations.edit', 'edit', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'PATCH storage-locations/{storageLocation}/legacy-count' => ['storage-locations.legacy.clear', 'clearLegacyCount', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'GET storage/activity' => ['storage.activity.index', 'index', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'GET storage/assignments' => ['storage.assignments.index', 'index', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'POST storage/assignments' => ['storage.assignments.store', 'store', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'GET storage/assignments/create' => ['storage.assignments.create', 'create', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'DELETE storage/assignments/{assignment}' => ['storage.assignments.destroy', 'destroy', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'PUT storage/assignments/{assignment}' => ['storage.assignments.update', 'update', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'GET storage/assignments/{assignment}/edit' => ['storage.assignments.edit', 'edit', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'POST storage/locations/{storageLocation}/temperatures' => ['storage.temperatures.store', 'storeReading', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'GET storage/locations/{storageLocation}/temperatures/create' => ['storage.temperatures.create', 'createReading', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'GET storage/monitoring' => ['storage.monitoring.index', 'index', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'GET storage/transfers' => ['storage.transfers.index', 'index', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'POST storage/transfers' => ['storage.transfers.store', 'store', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'GET storage/transfers/create' => ['storage.transfers.create', 'create', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff', 'can:manage-storage']],
        'GET storage/{path}' => ['storage.local', 'Closure', []],
        'PUT storage/{path}' => ['storage.local.upload', 'Closure', []],
        'GET supplier' => ['supplier.dashboard', 'index', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:supplier']],
        'GET supplier/orders/history' => ['supplier.orders.history', 'history', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:supplier']],
        'GET supplier/orders/pending' => ['supplier.orders.pending', 'pending', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:supplier']],
        'GET supplier/orders/{purchase}' => ['supplier.orders.show', 'show', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:supplier']],
        'PATCH supplier/orders/{purchase}/approve' => ['supplier.orders.approve', 'approve', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:supplier']],
        'PATCH supplier/orders/{purchase}/reject' => ['supplier.orders.reject', 'reject', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:supplier']],
        'GET supplier/profile' => ['supplier.profile', 'show', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:supplier']],
        'PATCH supplier/profile/contact' => ['supplier.profile.contact', 'updateContact', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:supplier']],
        'PUT supplier/profile/password' => ['supplier.profile.password', 'updatePassword', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:supplier']],
        'GET suppliers' => ['suppliers.index', 'index', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'POST suppliers' => ['suppliers.store', 'store', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'GET suppliers/create' => ['suppliers.create', 'create', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'DELETE suppliers/{supplier}' => ['suppliers.destroy', 'destroy', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'GET suppliers/{supplier}' => ['suppliers.show', 'show', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'PUT|PATCH suppliers/{supplier}' => ['suppliers.update', 'update', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'GET suppliers/{supplier}/edit' => ['suppliers.edit', 'edit', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'GET up' => [null, 'Closure', []],
        'GET waste-expiry' => ['waste-expiry.index', 'index', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'POST waste-expiry' => ['waste-expiry.store', 'store', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'GET waste-expiry/create' => ['waste-expiry.create', 'create', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'DELETE waste-expiry/{wasteExpiryRecord}' => ['waste-expiry.destroy', 'destroy', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'GET waste-expiry/{wasteExpiryRecord}' => ['waste-expiry.show', 'show', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'PUT|PATCH waste-expiry/{wasteExpiryRecord}' => ['waste-expiry.update', 'update', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'GET waste-expiry/{wasteExpiryRecord}/edit' => ['waste-expiry.edit', 'edit', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
        'PATCH waste-expiry/{wasteExpiryRecord}/restore' => ['waste-expiry.restore', 'restore', ['web', 'auth', 'active', NoCacheMiddleware::class, 'role:admin,staff']],
    ];

    private function actualRoutes(): array
    {
        $routes = [];

        /** @var Route $route */
        foreach (app('router')->getRoutes() as $route) {
            $methods = implode('|', array_values(array_diff($route->methods(), ['HEAD'])));
            $action = $route->getActionName();

            $routes["{$methods} {$route->uri()}"] = [
                $route->getName(),
                $action === 'Closure' ? 'Closure' : substr($action, strrpos($action, '@') + 1),
                $route->gatherMiddleware(),
            ];
        }

        return $routes;
    }

    public function test_no_route_is_added_or_removed(): void
    {
        $expected = array_keys(self::ROUTES);
        $actual = array_keys($this->actualRoutes());
        sort($expected);
        sort($actual);

        $this->assertCount(93, $actual);
        $this->assertSame([], array_values(array_diff($expected, $actual)), 'Routes missing');
        $this->assertSame([], array_values(array_diff($actual, $expected)), 'Routes added');
    }

    public function test_every_route_keeps_its_name_action_and_middleware(): void
    {
        $actual = $this->actualRoutes();

        foreach (self::ROUTES as $route => [$name, $action, $middleware]) {
            $this->assertArrayHasKey($route, $actual, "{$route} is missing");
            $this->assertSame($name, $actual[$route][0], "{$route}: route name changed");
            $this->assertSame($action, $actual[$route][1], "{$route}: controller action changed");
            $this->assertSame($middleware, $actual[$route][2], "{$route}: middleware changed");
        }
    }

    public function test_route_names_are_unique_and_resolve_to_the_same_urls(): void
    {
        $named = array_filter(array_map(fn ($row) => $row[0], self::ROUTES));

        $this->assertCount(90, $named);
        $this->assertCount(90, array_unique($named));

        // A few URLs built from names, as views, redirects and tests use them
        $this->assertSame(url('/inventory/7/edit'), route('inventory.edit', 7));
        $this->assertSame(url('/purchases/7/receive'), route('purchases.receive', 7));
        $this->assertSame(url('/storage/locations/7/temperatures/create'), route('storage.temperatures.create', 7));
        $this->assertSame(url('/waste-expiry/7'), route('waste-expiry.show', 7));
        $this->assertSame(url('/supplier/orders/7/approve'), route('supplier.orders.approve', 7));
        $this->assertSame(url('/admin/supplier-accounts/7/status'), route('admin.supplier-accounts.status', 7));
        $this->assertSame(url('/reports/purchases/export/csv'), route('reports.export', ['purchases', 'csv']));
    }
}
