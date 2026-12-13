<?php

namespace Tests\Feature\Deployment;

use App\Console\Commands\CreateFirstAdmin;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Two admin:create-first attempts at the same time, each in its own PHP
 * process with its own database session (tests/Support/create-first-admin-worker.php),
 * against chicago_chicken_inventory_test only.
 *
 * On an empty users table a SELECT ... FOR UPDATE only takes InnoDB gap
 * locks, which do not block each other, so without the cache_locks lock both
 * attempts could pass the "no administrator yet" check.
 *
 * This class does not use RefreshDatabase: the workers commit for real. It
 * only removes what it created (users with an @admin-race.test address and
 * the command's lock row).
 */
class CreateFirstAdminConcurrencyTest extends TestCase
{
    private const DOMAIN = '@admin-race.test';

    private const PASSWORD = 'Race-Admin-2026!';

    /** @var array<int, array{process: resource, out: string, err: string}> */
    private array $workers = [];

    private ?string $pauseFile = null;

    private ?string $readyFile = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', DB::connection()->getDatabaseName());
        $this->cleanUp();

        // These tests need a users table with no active administrator. The
        // test database is rebuilt by RefreshDatabase in other classes, so a
        // leftover admin would only come from an aborted run elsewhere.
        $this->assertSame(0, User::where('role', 'admin')->where('is_active', true)->count(),
            'The test database already has an active administrator; these tests need none.');
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            if (is_resource($worker['process'])) {
                proc_terminate($worker['process']);
                proc_close($worker['process']);
            }

            @unlink($worker['out']);
            @unlink($worker['err']);
        }

        foreach ([$this->pauseFile, $this->readyFile] as $file) {
            if ($file !== null) {
                @unlink($file);
            }
        }

        $this->cleanUp();

        parent::tearDown();
    }

    private function cleanUp(): void
    {
        User::where('email', 'like', '%' . self::DOMAIN)->delete();
        DB::table('cache_locks')->where('key', 'like', '%' . CreateFirstAdmin::LOCK_NAME)->delete();
    }

    // Start one worker; returns its index in $this->workers
    private function startWorker(string $who, array $extraEnv = []): int
    {
        $env = array_merge(getenv(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => DB::connection()->getDatabaseName(),
            'SESSION_DRIVER' => 'array',
            'CACHE_STORE' => 'array', // the command uses the "database" store itself
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
            'BCRYPT_ROUNDS' => '4',
            'LOG_CHANNEL' => 'null',
        ], $extraEnv);

        $out = tempnam(sys_get_temp_dir(), 'ccc-admin-out');
        $err = tempnam(sys_get_temp_dir(), 'ccc-admin-err');

        $process = proc_open(
            [PHP_BINARY, base_path('tests/Support/create-first-admin-worker.php'), "Race {$who}", strtolower($who) . self::DOMAIN, self::PASSWORD],
            [1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']],
            $pipes,
            base_path(),
            $env
        );

        $this->assertIsResource($process, "Worker {$who} did not start.");
        $this->workers[] = ['process' => $process, 'out' => $out, 'err' => $err];

        return array_key_last($this->workers);
    }

    // Wait for a worker to finish and return its result
    private function finish(int $index): string
    {
        $worker = $this->workers[$index];
        $deadline = microtime(true) + 60;

        while (proc_get_status($worker['process'])['running'] && microtime(true) < $deadline) {
            usleep(20000);
        }

        $this->assertFalse(proc_get_status($worker['process'])['running'], 'A worker did not finish within 60 seconds.');
        proc_close($worker['process']);

        $output = json_decode((string) file_get_contents($worker['out']), true);
        $this->assertIsArray($output, 'Worker output: ' . file_get_contents($worker['out']) . ' ' . file_get_contents($worker['err']));

        return $output['result'];
    }

    private function activeAdmins()
    {
        return User::where('role', 'admin')->where('is_active', true)->pluck('email');
    }

    public function test_a_second_attempt_cannot_create_an_admin_while_the_first_is_creating_one(): void
    {
        $this->pauseFile = tempnam(sys_get_temp_dir(), 'ccc-admin-pause');
        $this->readyFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ccc-admin-ready-' . uniqid();

        // A holds the lock and has passed the "no administrator" check; it
        // pauses just before inserting its user
        $first = $this->startWorker('First', ['ADMIN_WORKER_PAUSE' => $this->pauseFile, 'ADMIN_WORKER_READY' => $this->readyFile]);

        $deadline = microtime(true) + 30;
        while (! file_exists($this->readyFile) && microtime(true) < $deadline) {
            usleep(20000);
        }
        $this->assertFileExists($this->readyFile, 'The first worker never reached the insert.');

        // B tries while A is in the middle: nobody exists yet, but B must not create one
        $second = $this->startWorker('Second');
        $this->assertSame(CreateFirstAdmin::BUSY, $this->finish($second));
        $this->assertCount(0, $this->activeAdmins(), 'Nothing is committed while the first attempt is paused.');

        unlink($this->pauseFile);
        $this->assertSame(CreateFirstAdmin::CREATED, $this->finish($first));

        $this->assertSame(['first' . self::DOMAIN], $this->activeAdmins()->all());
        $this->assertSame(0, DB::table('cache_locks')->where('key', 'like', '%' . CreateFirstAdmin::LOCK_NAME)->count(), 'The lock is released.');

        // A later attempt is refused because an administrator now exists
        $third = $this->startWorker('Third');
        $this->assertSame(CreateFirstAdmin::ADMIN_EXISTS, $this->finish($third));
        $this->assertCount(1, $this->activeAdmins());
    }

    public function test_simultaneous_attempts_create_exactly_one_admin(): void
    {
        $outcomes = [];

        foreach (range(1, 5) as $round) {
            $this->cleanUp();

            // Both start at the same moment, after both processes have booted
            $startAt = (string) (microtime(true) + 2.5);
            $a = $this->startWorker("A{$round}", ['ADMIN_WORKER_START_AT' => $startAt]);
            $b = $this->startWorker("B{$round}", ['ADMIN_WORKER_START_AT' => $startAt]);

            $results = [$this->finish($a), $this->finish($b)];
            sort($results);
            $outcomes[] = implode('+', $results);

            $this->assertCount(1, $this->activeAdmins(), "Round {$round}: exactly one administrator (" . implode(', ', $results) . ').');
            $this->assertContains(CreateFirstAdmin::CREATED, $results);
            $this->assertEmpty(array_diff($results, [CreateFirstAdmin::CREATED, CreateFirstAdmin::BUSY, CreateFirstAdmin::ADMIN_EXISTS]), 'Unexpected result: ' . implode(', ', $results));
            $this->assertSame(0, DB::table('cache_locks')->where('key', 'like', '%' . CreateFirstAdmin::LOCK_NAME)->count(), "Round {$round}: lock released.");
        }

        fwrite(STDERR, PHP_EOL . 'admin:create-first race outcomes: ' . implode(' | ', $outcomes) . PHP_EOL);
    }
}
