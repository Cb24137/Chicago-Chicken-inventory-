<?php

namespace Tests\Feature\Storage;

use App\Http\Requests\Storage\AssignInventoryRequest;
use App\Http\Requests\Storage\CorrectAssignmentRequest;
use App\Http\Requests\Storage\StorageLocationRequest;
use App\Http\Requests\Storage\TemperatureReadingRequest;
use App\Http\Requests\Storage\TransferInventoryRequest;
use App\Models\StorageAssignment;
use App\Models\StorageLocation;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\WorksWithStorage;
use Tests\TestCase;

/**
 * SS07 – Authorization (Module 3: Food Storage & Inventory Location).
 *
 * Every Storage Management route is found from the router itself, so a new
 * storage route is covered automatically. Each one is requested as a guest,
 * a supplier account and a disabled staff account; none of them may reach
 * the storage controllers, and the storage data must stay unchanged.
 */
class SS07StorageAuthorizationTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithStorage;

    private const REQUIRED_MIDDLEWARE = ['auth', 'active', 'role:admin,staff', 'can:manage-storage'];

    private User $staff;
    private User $admin;
    private StorageLocation $freezer;
    private StorageAssignment $assignment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => 'staff']);
        $this->admin = User::factory()->create(['role' => 'admin']);

        $item = $this->item(['item_name' => 'Chicken Wings']);
        $this->freezer = $this->location('Walk-in Freezer', ['min_temperature' => -22, 'max_temperature' => -15]);
        $this->assign($item, $this->freezer, '10')->assertSessionHas('success');
        $this->assignment = StorageAssignment::firstOrFail();

        auth()->logout();
    }

    /** @return array<string, LaravelRoute> every Module 3 route, keyed by name */
    private function storageRoutes(): array
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (LaravelRoute $route) => str_starts_with((string) $route->getName(), 'storage-locations.')
                || (str_starts_with((string) $route->getName(), 'storage.') && ! str_starts_with($route->getName(), 'storage.local')))
            ->keyBy(fn (LaravelRoute $route) => $route->getName())
            ->sortKeys()
            ->all();

        $this->assertGreaterThanOrEqual(20, count($routes), 'Expected the full set of Storage Management routes.');

        return $routes;
    }

    /** @return array{0: string, 1: string} method and URL with real records filled in */
    private function request(LaravelRoute $route): array
    {
        $parameters = [];
        foreach ($route->parameterNames() as $name) {
            $parameters[$name] = match ($name) {
                'storageLocation' => $this->freezer->id,
                'assignment' => $this->assignment->id,
                default => $this->fail("No test value for route parameter {$name} of {$route->getName()}"),
            };
        }

        $method = collect($route->methods())->reject(fn ($m) => $m === 'HEAD')->first();

        return [$method, route($route->getName(), $parameters)];
    }

    public function test_every_storage_route_requires_login_an_active_account_an_internal_role_and_the_manage_storage_permission(): void
    {
        foreach ($this->storageRoutes() as $name => $route) {
            $middleware = $route->gatherMiddleware();

            foreach (self::REQUIRED_MIDDLEWARE as $required) {
                $this->assertContains($required, $middleware, "{$name} is missing the {$required} middleware.");
            }
        }
    }

    public function test_guests_are_sent_to_the_login_page_from_every_storage_route_and_nothing_changes(): void
    {
        $before = $this->storageSnapshot();

        foreach ($this->storageRoutes() as $name => $route) {
            [$method, $url] = $this->request($route);

            $this->call($method, $url, ['quantity' => '1', 'name' => 'Hacked'])
                ->assertRedirect(route('login'));
            $this->assertGuest();
        }

        $this->assertSame($before, $this->storageSnapshot(), 'A guest request changed storage data.');
    }

    public function test_supplier_accounts_are_kept_out_of_every_storage_page_and_refused_every_storage_change(): void
    {
        $supplier = User::factory()->create(['role' => 'supplier', 'supplier_id' => Supplier::create(['name' => 'Fresh Farm'])->id]);
        $before = $this->storageSnapshot();

        foreach ($this->storageRoutes() as $name => $route) {
            [$method, $url] = $this->request($route);
            $response = $this->actingAs($supplier)->call($method, $url, ['quantity' => '1', 'name' => 'Hacked']);

            if ($method === 'GET') {
                // Back to their own portal, with an explanation
                $response->assertRedirect(route('supplier.dashboard'))
                    ->assertSessionHas('error', 'That page is only available to Chicago Chicken City staff.');
            } else {
                $response->assertForbidden();
            }
        }

        $this->assertSame($before, $this->storageSnapshot(), 'A supplier request changed storage data.');
    }

    public function test_disabled_staff_accounts_are_signed_out_from_every_storage_route_and_nothing_changes(): void
    {
        $disabled = User::factory()->create(['role' => 'staff', 'is_active' => false]);
        $before = $this->storageSnapshot();

        foreach ($this->storageRoutes() as $name => $route) {
            [$method, $url] = $this->request($route);

            $this->actingAs($disabled)->call($method, $url, ['quantity' => '1', 'name' => 'Hacked'])
                ->assertRedirect(route('login'))
                ->assertSessionHasErrors(['email' => 'Your account has been disabled. Please contact the administrator.']);
            $this->assertGuest();
        }

        $this->assertSame($before, $this->storageSnapshot(), 'A disabled account changed storage data.');
    }

    public function test_admin_and_staff_can_open_every_storage_page(): void
    {
        foreach ([$this->admin, $this->staff] as $user) {
            foreach ($this->storageRoutes() as $name => $route) {
                [$method, $url] = $this->request($route);

                if ($method === 'GET') {
                    $this->actingAs($user)->get($url)->assertOk();
                }
            }
        }
    }

    public function test_the_manage_storage_permission_allows_only_admin_and_staff(): void
    {
        $supplier = User::factory()->create(['role' => 'supplier']);

        $this->assertTrue(Gate::forUser($this->admin)->allows('manage-storage'));
        $this->assertTrue(Gate::forUser($this->staff)->allows('manage-storage'));
        $this->assertFalse(Gate::forUser($supplier)->allows('manage-storage'));
    }

    public function test_every_storage_form_checks_the_permission_again_when_it_is_submitted(): void
    {
        $supplier = User::factory()->create(['role' => 'supplier']);

        foreach ([AssignInventoryRequest::class, CorrectAssignmentRequest::class, StorageLocationRequest::class, TemperatureReadingRequest::class, TransferInventoryRequest::class] as $class) {
            $this->assertFalse((new $class())->setUserResolver(fn () => $supplier)->authorize(), "{$class} accepts a supplier.");
            $this->assertFalse((new $class())->setUserResolver(fn () => null)->authorize(), "{$class} accepts a guest.");
            $this->assertTrue((new $class())->setUserResolver(fn () => $this->staff)->authorize(), "{$class} refuses staff.");
        }
    }
}
