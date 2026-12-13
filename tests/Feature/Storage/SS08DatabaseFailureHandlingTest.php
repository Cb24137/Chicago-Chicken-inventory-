<?php

namespace Tests\Feature\Storage;

use App\Models\InventoryItem;
use App\Models\StorageAssignment;
use App\Models\StorageLocation;
use App\Models\StorageMovement;
use App\Models\User;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\WorksWithStorage;
use Tests\TestCase;

/**
 * SS08 – Database failure handling (Module 3).
 *
 * The database connection is made to fail for real: the test points the
 * application's MySQL connection at port 1, where nothing listens, which is
 * the same "connection refused" error the application gets when XAMPP MySQL
 * is stopped. XAMPP MySQL itself is never stopped and only the test
 * database (*_test) is used.
 *
 * Because the connection is dropped, this class cannot use RefreshDatabase
 * (its wrapping transaction would be lost). It records the highest id of
 * each table first and deletes only the rows it added afterwards.
 */
class SS08DatabaseFailureHandlingTest extends TestCase
{
    use WorksWithStorage;

    private const TABLES = ['activity_logs', 'notifications', 'storage_temperature_readings', 'storage_movements', 'storage_assignments', 'storage_locations', 'inventory_items', 'users'];

    // Stand-in credentials, so the test can prove they never reach the page or the log
    private const FAKE_USERNAME = 'ss08_db_user';
    private const FAKE_PASSWORD = 'SS08-Secret-Pa55word!';

    private User $staff;
    private array $highestIds = [];
    private ?string $logFile = null;

    protected function setUp(): void
    {
        parent::setUp();   // refuses any database not ending in _test

        if (! Schema::hasTable('storage_movements')) {
            Artisan::call('migrate');
        }

        foreach (self::TABLES as $table) {
            $this->highestIds[$table] = DB::table($table)->max('id') ?? 0;
        }

        $this->staff = User::factory()->create(['role' => 'staff']);
    }

    protected function tearDown(): void
    {
        $this->restoreDatabaseConnection();

        $database = DB::connection()->getDatabaseName();
        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException("Refusing to clean up \"{$database}\".");
        }

        foreach (self::TABLES as $table) {
            DB::table($table)->where('id', '>', $this->highestIds[$table])->delete();
        }

        if ($this->logFile && is_file($this->logFile)) {
            unlink($this->logFile);
        }

        parent::tearDown();
    }

    private function breakDatabaseConnection(): void
    {
        config([
            'database.connections.mysql.port' => 1,
            'database.connections.mysql.username' => self::FAKE_USERNAME,
            'database.connections.mysql.password' => self::FAKE_PASSWORD,
        ]);
        DB::purge('mysql');
    }

    private function restoreDatabaseConnection(): void
    {
        config([
            'database.connections.mysql.port' => env('DB_PORT', 3306),
            'database.connections.mysql.username' => env('DB_USERNAME', 'root'),
            'database.connections.mysql.password' => env('DB_PASSWORD', ''),
        ]);
        DB::purge('mysql');
    }

    // Write the application log to a temporary file the test can read
    private function captureLog(): void
    {
        $this->logFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss08-' . uniqid() . '.log';
        config(['logging.default' => 'ss08', 'logging.channels.ss08' => ['driver' => 'single', 'path' => $this->logFile, 'level' => 'debug']]);
        app('log')->forgetChannel('ss08');
    }

    /** Text that must never appear on a page shown to the user */
    private function sensitive(): array
    {
        return [
            self::FAKE_PASSWORD, substr(self::FAKE_PASSWORD, 0, 12), self::FAKE_USERNAME,
            env('DB_DATABASE'), 'SQLSTATE', 'PDOException', 'QueryException', 'Stack trace',
            'select ', 'insert into', 'vendor' . DIRECTORY_SEPARATOR, base_path(), 'DB_PASSWORD', 'DB_USERNAME',
        ];
    }

    /** @return array<string, string> every storage page (GET route) with real records filled in */
    private function storagePages(StorageLocation $location, StorageAssignment $assignment): array
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (LaravelRoute $route) => in_array('GET', $route->methods(), true)
                && (str_starts_with((string) $route->getName(), 'storage-locations.')
                    || (str_starts_with((string) $route->getName(), 'storage.') && ! str_starts_with($route->getName(), 'storage.local'))))
            ->mapWithKeys(fn (LaravelRoute $route) => [$route->getName() => route($route->getName(), collect($route->parameterNames())
                ->mapWithKeys(fn ($name) => [$name => $name === 'assignment' ? $assignment->id : $location->id])->all())])
            ->sortKeys()
            ->all();
    }

    public function test_every_storage_page_shows_a_safe_message_without_credentials_or_technical_details_when_the_database_cannot_be_reached(): void
    {
        $item = $this->item(['item_name' => 'SS08 Chicken Wings']);
        $freezer = $this->location('SS08 Walk-in Freezer', ['min_temperature' => -22, 'max_temperature' => -15]);
        $this->assign($item, $freezer, '10')->assertSessionHas('success');
        $pages = $this->storagePages($freezer, StorageAssignment::firstWhere('storage_location_id', $freezer->id));
        $this->assertCount(12, $pages);

        config(['app.debug' => true]);   // worst case: debug mode is still on (as in the local .env)
        $this->breakDatabaseConnection();

        // Every page is checked; all problems are reported together
        $problems = [];

        foreach ($pages as $name => $url) {
            $response = $this->actingAs($this->staff)->get($url);
            $html = $response->getContent();

            if ($response->status() !== 503 || ! str_contains($html, 'Cannot connect to the MySQL database')) {
                $problems[] = "{$name}: HTTP {$response->status()} instead of the 503 \"Cannot connect to the MySQL database\" page";
            }

            $leaked = array_values(array_filter($this->sensitive(), fn ($hidden) => str_contains($html, $hidden)));
            if ($leaked !== []) {
                $problems[] = "{$name}: shows " . implode(', ', $leaked);
            }
        }

        $this->assertSame([], $problems, "Storage pages that did not handle the database failure safely:\n - " . implode("\n - ", $problems));
    }

    // Regression: the Add Location controller does not query the database, so
    // the first query runs inside the layout while the page is drawn and
    // arrives wrapped in a ViewException. It used to give HTTP 500 with SQL,
    // the database name and file paths (debug mode).
    public function test_the_add_location_page_shows_the_safe_page_when_the_database_fails_while_the_page_is_drawn(): void
    {
        $this->captureLog();
        config(['app.debug' => true]);   // worst case, as in the local .env
        $this->actingAs($this->staff);
        $this->breakDatabaseConnection();

        $response = $this->get(route('storage-locations.create'));

        $response->assertStatus(503)->assertSee('Cannot connect to the MySQL database');
        foreach ($this->sensitive() as $hidden) {
            $response->assertDontSee($hidden, false);
        }

        // The log still records the real database error for the administrator
        $this->restoreDatabaseConnection();
        $log = file_get_contents($this->logFile);
        $this->assertStringContainsString('SQLSTATE[HY000] [2002]', $log);
        $this->assertStringContainsString('QueryException(code: 2002)', $log);
        $this->assertStringNotContainsString(self::FAKE_PASSWORD, $log);
    }

    // The fix only unwraps database errors: any other error while a page is
    // drawn is still a normal server error, so real view bugs are not hidden
    public function test_a_view_error_that_is_not_a_database_failure_is_still_a_server_error(): void
    {
        // Debug off: the debug page would show this file's source, including the text checked below
        config(['app.debug' => false]);

        Route::get('/ss08-view-error', function () {
            throw new \Illuminate\View\ViewException('Undefined variable $total', 0, 1, __FILE__, __LINE__, new RuntimeException('Undefined variable $total'));
        });

        $this->get('/ss08-view-error')->assertStatus(500)->assertDontSee('Cannot connect to the MySQL database');
    }

    public function test_a_storage_change_sent_during_the_failure_is_refused_safely_and_nothing_is_half_saved(): void
    {
        $item = $this->item(['item_name' => 'SS08 Chicken Breast']);
        $freezer = $this->location('SS08 Walk-in Freezer');
        config(['app.debug' => true]);

        $this->breakDatabaseConnection();
        $response = $this->assign($item, $freezer, '12');

        $response->assertStatus(503)->assertSee('Cannot connect to the MySQL database');
        foreach ($this->sensitive() as $hidden) {
            $response->assertDontSee($hidden, false);
        }

        $this->restoreDatabaseConnection();
        $this->assertSame(0, StorageAssignment::where('inventory_item_id', $item->id)->count());
        $this->assertSame(0, StorageMovement::where('inventory_item_id', $item->id)->count());
        $this->assertSame('30.00', InventoryItem::find($item->id)->quantity, 'Module 1 stock must be untouched.');
    }

    public function test_the_failure_is_written_to_the_application_log_without_the_database_password(): void
    {
        $this->captureLog();
        $freezer = $this->location('SS08 Walk-in Freezer');

        $this->breakDatabaseConnection();
        $this->actingAs($this->staff)->get(route('storage-locations.show', $freezer))->assertStatus(503);
        $this->restoreDatabaseConnection();

        $log = file_get_contents($this->logFile);

        // The administrator can see what went wrong ...
        $this->assertMatchesRegularExpression('/\] \w+\.ERROR: /', $log);
        $this->assertStringContainsString('SQLSTATE[HY000] [2002]', $log);
        $this->assertStringContainsString('QueryException(code: 2002)', $log);

        // ... but the password is never written (PHP 8.2 hides PDO's password argument)
        $this->assertStringNotContainsString(self::FAKE_PASSWORD, $log);
        $this->assertStringNotContainsString(substr(self::FAKE_PASSWORD, 0, 12), $log);
    }

    public function test_storage_pages_and_forms_work_again_as_soon_as_the_connection_is_restored(): void
    {
        $item = $this->item(['item_name' => 'SS08 Chicken Thighs']);
        $freezer = $this->location('SS08 Walk-in Freezer');

        $this->breakDatabaseConnection();
        $this->actingAs($this->staff)->get(route('storage-locations.index'))->assertStatus(503);
        $this->assign($item, $freezer, '8')->assertStatus(503);

        // Connection restored: no restart, no manual clean-up
        $this->restoreDatabaseConnection();

        $this->actingAs($this->staff)->get(route('storage-locations.index', ['search' => 'SS08']))
            ->assertOk()->assertSee('SS08 Walk-in Freezer');

        $this->assign($item, $freezer, '8')->assertSessionHas('success');
        $this->assertSame('8.00', StorageAssignment::where('inventory_item_id', $item->id)->value('quantity'));

        $this->get(route('storage-locations.show', $freezer))->assertOk()->assertSee('SS08 Chicken Thighs')->assertSee('8 kg');
    }
}
