<?php

namespace Tests\Feature\Deployment;

use App\Console\Commands\CreateFirstAdmin;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use PDOException;
use Tests\TestCase;

class CreateFirstAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Railway-Admin-2026!';

    private const PASSWORD_QUESTION = 'Password (hidden; at least 12 characters with upper and lower case letters, a number and a symbol)';

    private ?string $logFile = null;

    protected function tearDown(): void
    {
        if ($this->logFile && is_file($this->logFile)) {
            unlink($this->logFile);
        }

        parent::tearDown();
    }

    // Answers the four prompts; the confirmation answer is optional
    private function runCommand(string $name, string $email, string $password, string $confirmation, ?bool $confirm = true)
    {
        $command = $this->artisan('admin:create-first')
            ->expectsQuestion('Full name', $name)
            ->expectsQuestion('Email address', $email)
            ->expectsQuestion(self::PASSWORD_QUESTION, $password)
            ->expectsQuestion('Confirm the password', $confirmation);

        if ($confirm !== null) {
            $command->expectsConfirmation('Create administrator "' . $name . '" <' . strtolower(trim($email)) . '>?', $confirm ? 'yes' : 'no');
        }

        return $command;
    }

    private function captureLog(): void
    {
        $this->logFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'admin-create-' . uniqid() . '.log';
        config(['logging.default' => 'admin_create', 'logging.channels.admin_create' => ['driver' => 'single', 'path' => $this->logFile, 'level' => 'debug']]);
        app('log')->forgetChannel('admin_create');
    }

    public function test_it_creates_an_active_administrator_with_a_hashed_password(): void
    {
        $this->captureLog();

        $this->runCommand('Aisyah Rahman', '  Owner@ChicagoChicken.example ', self::PASSWORD, self::PASSWORD)
            ->expectsOutputToContain('Administrator account created for owner@chicagochicken.example')
            ->doesntExpectOutputToContain(self::PASSWORD)
            ->assertSuccessful();

        $admin = User::where('email', 'owner@chicagochicken.example')->firstOrFail();

        $this->assertSame('Aisyah Rahman', $admin->name);
        $this->assertSame('admin', $admin->role);
        $this->assertTrue($admin->is_active);
        $this->assertTrue($admin->isAdmin());
        $this->assertNull($admin->supplier_id);
        $this->assertNotSame(self::PASSWORD, $admin->getRawOriginal('password'));
        $this->assertTrue(Hash::check(self::PASSWORD, $admin->getRawOriginal('password')));
        $this->assertSame(1, User::count());

        // Logged for the audit trail, without the password or the email
        $log = (string) @file_get_contents($this->logFile);
        $this->assertStringContainsString('First administrator account created', $log);
        $this->assertStringNotContainsString(self::PASSWORD, $log);
        $this->assertStringNotContainsString('owner@chicagochicken.example', $log);
    }

    public function test_the_new_administrator_can_sign_in_and_open_the_admin_area(): void
    {
        $this->runCommand('First Admin', 'first.admin@example.com', self::PASSWORD, self::PASSWORD)->assertSuccessful();

        $this->post('/login', ['email' => 'first.admin@example.com', 'password' => self::PASSWORD])
            ->assertRedirect('/dashboard');

        $this->assertAuthenticated();
        $this->get(route('admin.staff.index'))->assertOk();
    }

    public function test_it_refuses_when_an_active_administrator_already_exists(): void
    {
        $existing = User::factory()->create(['email' => 'boss@example.com']);
        $existing->forceFill(['role' => 'admin', 'is_active' => true])->save();

        $this->artisan('admin:create-first')
            ->expectsOutputToContain('An active administrator already exists')
            ->assertFailed();

        $this->assertSame(1, User::count());
    }

    public function test_it_can_recover_when_the_only_administrator_is_disabled(): void
    {
        $disabled = User::factory()->create(['email' => 'old.admin@example.com']);
        $disabled->forceFill(['role' => 'admin', 'is_active' => false])->save();

        $this->runCommand('New Admin', 'new.admin@example.com', self::PASSWORD, self::PASSWORD)->assertSuccessful();

        $this->assertTrue(User::where('email', 'new.admin@example.com')->firstOrFail()->isAdmin());
        $this->assertFalse($disabled->fresh()->is_active);
    }

    public function test_an_existing_account_with_the_same_email_is_never_changed_or_promoted(): void
    {
        $staff = User::factory()->create(['email' => 'staff.member@example.com', 'password' => 'Old-staff-pass1']);
        $staff->forceFill(['role' => 'staff'])->save();
        $hashBefore = $staff->fresh()->getRawOriginal('password');

        // Same address with different case and spaces
        $this->runCommand('Staff Member', ' STAFF.Member@Example.com ', self::PASSWORD, self::PASSWORD, confirm: null)
            ->expectsOutputToContain('An account with this email address already exists. It was not changed.')
            ->assertFailed();

        $staff->refresh();
        $this->assertSame('staff', $staff->role);
        $this->assertSame($hashBefore, $staff->getRawOriginal('password'));
        $this->assertSame(1, User::count());
    }

    public function test_passwords_that_do_not_match_are_rejected(): void
    {
        $this->runCommand('First Admin', 'first.admin@example.com', self::PASSWORD, 'Railway-Admin-2027!', confirm: null)
            ->expectsOutputToContain('No account was created.')
            ->doesntExpectOutputToContain(self::PASSWORD)
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_weak_passwords_are_rejected(): void
    {
        foreach (['short1!A', 'alllowercase-123', 'NoNumbersHere!!', 'NoSymbols12345'] as $weak) {
            $this->runCommand('First Admin', 'first.admin@example.com', $weak, $weak, confirm: null)
                ->expectsOutputToContain('No account was created.')
                ->doesntExpectOutputToContain($weak)
                ->assertFailed();
        }

        $this->assertSame(0, User::count());
    }

    public function test_an_invalid_email_or_missing_name_is_rejected(): void
    {
        $this->runCommand('First Admin', 'not-an-email', self::PASSWORD, self::PASSWORD, confirm: null)->assertFailed();
        $this->runCommand('', 'first.admin@example.com', self::PASSWORD, self::PASSWORD, confirm: null)->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_nothing_is_created_when_the_confirmation_is_declined(): void
    {
        $this->runCommand('First Admin', 'first.admin@example.com', self::PASSWORD, self::PASSWORD, confirm: false)
            ->expectsOutputToContain('Cancelled. No account was created.')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_it_refuses_to_run_without_interaction(): void
    {
        $this->artisan('admin:create-first', ['--no-interaction' => true])
            ->expectsOutputToContain('Run this command interactively')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    // A realistic database failure for the first query matching $sqlStart,
    // carrying the SQL and its bindings as a real QueryException does
    private function failQueries(string $sqlStart, bool &$enabled): void
    {
        DB::beforeExecuting(function (string $query, array $bindings) use ($sqlStart, &$enabled) {
            if ($enabled && str_starts_with(strtolower(ltrim($query)), $sqlStart)) {
                $previous = new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
                $previous->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];

                throw new QueryException('mysql', $query, $bindings, $previous, [
                    'host' => config('database.connections.mysql.host'),
                    'database' => config('database.connections.mysql.database'),
                ]);
            }
        });
    }

    private function lockRows(): int
    {
        return DB::table('cache_locks')->where('key', 'like', '%' . CreateFirstAdmin::LOCK_NAME)->count();
    }

    // Text that must never be printed or logged after a database error
    private function sensitive(): array
    {
        return [
            self::PASSWORD, '$2y$', 'insert into', 'select ', 'SQLSTATE', 'QueryException', 'gone away',
            (string) config('database.connections.mysql.database'), (string) config('database.connections.mysql.username'),
        ];
    }

    public function test_a_database_error_while_creating_shows_a_safe_message_and_releases_the_lock(): void
    {
        $this->captureLog();
        $fail = true;
        $this->failQueries('insert into `users`', $fail);

        $command = $this->runCommand('First Admin', 'first.admin@example.com', self::PASSWORD, self::PASSWORD)
            ->expectsOutputToContain('The database could not complete the request. No account was created.');

        foreach ($this->sensitive() as $text) {
            $command->doesntExpectOutputToContain($text);
        }

        $command->assertFailed()->run();

        $this->assertSame(0, User::count());
        $this->assertSame(0, $this->lockRows(), 'The lock must be released after the error.');

        // Only the kind of error is logged
        $log = (string) @file_get_contents($this->logFile);
        $this->assertStringContainsString('admin:create-first stopped because of a database error', $log);
        $this->assertStringContainsString('"driver_code":2006', $log);
        foreach (array_diff($this->sensitive(), ['SQLSTATE', 'QueryException']) as $text) {
            $this->assertStringNotContainsString($text, $log);
        }

        // Once the database works again, the command works: nothing was left locked
        $fail = false;
        $this->runCommand('First Admin', 'first.admin@example.com', self::PASSWORD, self::PASSWORD)->assertSuccessful();
        $this->assertTrue(User::where('email', 'first.admin@example.com')->firstOrFail()->isAdmin());
        $this->assertSame(0, $this->lockRows());
    }

    public function test_a_database_error_on_the_first_check_shows_a_safe_message(): void
    {
        $fail = true;
        $this->failQueries('select exists', $fail);

        $command = $this->artisan('admin:create-first')
            ->expectsOutputToContain('The database could not complete the request. No account was created.');

        foreach ($this->sensitive() as $text) {
            $command->doesntExpectOutputToContain($text);
        }

        $command->assertFailed()->run();
        $fail = false;
        $this->assertSame(0, User::count());
    }

    public function test_it_refuses_while_another_run_holds_the_lock_and_leaves_that_lock_alone(): void
    {
        $other = Cache::store('database')->lock(CreateFirstAdmin::LOCK_NAME, 60);
        $this->assertTrue($other->get());

        $this->runCommand('First Admin', 'first.admin@example.com', self::PASSWORD, self::PASSWORD)
            ->expectsOutputToContain('Another admin:create-first run is in progress. No account was created.')
            ->assertFailed();

        $this->assertSame(0, User::count());
        $this->assertSame(1, $this->lockRows(), "The other run's lock is not released by this run.");

        $other->release();
        $this->runCommand('First Admin', 'first.admin@example.com', self::PASSWORD, self::PASSWORD)->assertSuccessful();
    }

    public function test_the_lock_is_kept_in_the_database_whatever_the_cache_store(): void
    {
        // phpunit.xml uses CACHE_STORE=array; the command still locks in MySQL
        $this->assertSame('array', config('cache.default'));
        $this->assertTrue(Schema::hasTable('cache_locks'));

        DB::enableQueryLog();
        $this->runCommand('First Admin', 'first.admin@example.com', self::PASSWORD, self::PASSWORD)->assertSuccessful();

        $lockQueries = collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains($sql, 'cache_locks'));
        $this->assertTrue($lockQueries->contains(fn ($sql) => str_starts_with($sql, 'insert into `cache_locks`')), 'The lock is taken in cache_locks.');
        $this->assertTrue($lockQueries->contains(fn ($sql) => str_starts_with($sql, 'delete from `cache_locks`')), 'The lock is released.');
        $this->assertSame(0, $this->lockRows());
    }

    public function test_the_password_cannot_be_passed_as_an_option(): void
    {
        $this->expectException(\Symfony\Component\Console\Exception\InvalidOptionException::class);

        $this->artisan('admin:create-first', ['--password' => self::PASSWORD])->run();
    }
}
