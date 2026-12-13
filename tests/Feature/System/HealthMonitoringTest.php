<?php

namespace Tests\Feature\System;

use App\Services\Health\SystemHealth;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Availability tactics 4 (heartbeat), 5 (ping/echo) and 6 (process
 * monitoring), and the /up health page.
 *
 * These are three different mechanisms:
 *  - ping/echo: the application asks MySQL "SELECT 1" and waits for the answer;
 *  - heartbeat: a scheduled command writes a timestamp every minute; a
 *    missing or old one means the scheduler (or the machine) stopped;
 *  - process monitoring: the operating system's process list (tasklist on
 *    Windows) is checked for the MySQL server process. It only detects and
 *    reports; nothing is restarted.
 *
 * "MySQL stopped" is simulated by pointing the connection at port 1, where
 * nothing listens. The real XAMPP MySQL service is never stopped. This class
 * writes nothing to the database (heartbeat files go to a fake disk).
 */
class HealthMonitoringTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['health.processes' => ['mysqld.exe'], 'health.heartbeat.max_age_seconds' => 180, 'health.heartbeat.required' => false]);
    }

    protected function tearDown(): void
    {
        $this->startDatabase();

        parent::tearDown();
    }

    private function stopDatabase(): void
    {
        config(['database.connections.mysql.port' => 1]);
        DB::purge('mysql');
    }

    private function startDatabase(): void
    {
        config(['database.connections.mysql.port' => env('DB_PORT', 3306)]);
        DB::purge('mysql');
    }

    // The process list as the operating system would print it
    private function fakeProcessList(array $names): void
    {
        $output = PHP_OS_FAMILY === 'Windows'
            ? implode("\r\n", array_map(fn ($name) => "\"{$name}\",\"1234\",\"Services\",\"0\",\"10,000 K\"", $names))
            : implode("\n", array_map(fn ($name) => "/usr/sbin/{$name}", array_map(fn ($n) => preg_replace('/\.exe$/', '', $n), $names)));

        if (PHP_OS_FAMILY !== 'Windows') {
            config(['health.processes' => ['mysqld']]);
        }

        Process::fake(['*' => Process::result(output: $output)]);
    }

    // ---------- Tactic 5: ping/echo ----------

    public function test_ping_echo_gets_an_answer_from_mysql_and_times_it(): void
    {
        $result = app(SystemHealth::class)->database();

        $this->assertTrue($result['ok']);
        $this->assertIsFloat($result['milliseconds']);
        $this->assertLessThan(5000, $result['milliseconds']);
    }

    public function test_ping_echo_reports_mysql_not_answering_without_exposing_the_error(): void
    {
        Log::spy();
        $this->stopDatabase();

        $result = app(SystemHealth::class)->database();

        $this->assertSame(['ok', 'milliseconds'], array_keys($result));
        $this->assertFalse($result['ok']);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message) => str_contains($message, 'database did not answer'));

        // Recovers on the next check once MySQL answers again
        $this->startDatabase();
        $this->assertTrue(app(SystemHealth::class)->database()['ok']);
    }

    public function test_the_up_page_is_200_when_mysql_answers_and_500_without_details_when_it_does_not(): void
    {
        config(['app.debug' => false]);

        $this->get('/up')->assertOk()->assertSee('Application up');

        $this->stopDatabase();
        $response = $this->get('/up');
        $response->assertStatus(500)->assertSee('Application experiencing problems');
        foreach (['SQLSTATE', '3306', 'Connection:', config('database.connections.mysql.database'), config('database.connections.mysql.username'), 'Database unavailable'] as $hidden) {
            $response->assertDontSee($hidden, false);
        }

        $this->startDatabase();
        $this->get('/up')->assertOk();
    }

    // ---------- Tactic 4: heartbeat ----------

    public function test_the_heartbeat_command_records_a_beat_with_the_database_result(): void
    {
        $health = app(SystemHealth::class);
        $this->assertSame('missing', $health->heartbeat()['status']);

        $this->freezeSecond();
        $this->artisan('health:heartbeat')->expectsOutputToContain('database answering')->assertExitCode(0);

        $beat = json_decode(Storage::disk('local')->get('health/heartbeat.json'), true);
        $this->assertSame(now()->toIso8601String(), $beat['beat_at']);
        $this->assertTrue($beat['database_ok']);
        $this->assertSame(['status' => 'ok', 'beat_at' => now()->toIso8601String(), 'age_seconds' => 0], $health->heartbeat());
    }

    public function test_a_heartbeat_becomes_delayed_when_beats_stop_arriving(): void
    {
        $health = app(SystemHealth::class);
        $this->freezeSecond();
        $health->recordHeartbeat();

        $this->travel(180)->seconds();
        $this->assertSame(['ok', 180], [$health->heartbeat()['status'], $health->heartbeat()['age_seconds']]);

        // Two missed beats and a bit: delayed
        $this->travel(1)->seconds();
        $this->assertSame(['delayed', 181], [$health->heartbeat()['status'], $health->heartbeat()['age_seconds']]);

        // A new beat makes it ok again
        $health->recordHeartbeat();
        $this->assertSame('ok', $health->heartbeat()['status']);
    }

    public function test_a_heartbeat_sent_while_mysql_is_down_is_reported_as_failing(): void
    {
        $this->stopDatabase();
        $this->artisan('health:heartbeat')->expectsOutputToContain('NOT answering')->assertExitCode(1);
        $this->startDatabase();

        $this->assertSame('failing', app(SystemHealth::class)->heartbeat()['status']);
    }

    public function test_a_damaged_heartbeat_file_is_reported_as_missing(): void
    {
        Storage::disk('local')->put('health/heartbeat.json', '{not json');

        $this->assertSame('missing', app(SystemHealth::class)->heartbeat()['status']);
    }

    public function test_the_heartbeat_is_scheduled_every_minute(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'health:heartbeat'));

        $this->assertNotNull($event, 'health:heartbeat should be scheduled.');
        $this->assertSame('* * * * *', $event->expression);
    }

    public function test_a_required_heartbeat_that_is_missing_or_delayed_makes_the_up_page_fail(): void
    {
        config(['app.debug' => false, 'health.heartbeat.required' => true]);

        $this->get('/up')->assertStatus(500);

        app(SystemHealth::class)->recordHeartbeat();
        $this->get('/up')->assertOk();

        $this->travel(10)->minutes();
        $this->get('/up')->assertStatus(500)->assertDontSee('Heartbeat');
    }

    // ---------- Tactic 6: process monitoring ----------

    public function test_the_mysql_server_process_is_found_in_the_process_list(): void
    {
        $this->fakeProcessList(['System', 'httpd.exe', 'mysqld.exe', 'php.exe']);

        $processes = app(SystemHealth::class)->processes();

        $this->assertSame([true], array_values($processes));
        Process::assertRan(fn ($process) => str_contains($process->command, PHP_OS_FAMILY === 'Windows' ? 'tasklist' : 'ps'));
    }

    public function test_a_stopped_mysql_server_process_is_reported_as_not_running(): void
    {
        $this->fakeProcessList(['System', 'httpd.exe', 'php.exe']);

        $this->assertSame([false], array_values(app(SystemHealth::class)->processes()));
    }

    public function test_an_unreadable_process_list_is_reported_as_unknown_not_as_running(): void
    {
        Process::fake(['*' => Process::result(output: '', errorOutput: 'Access denied', exitCode: 1)]);

        $this->assertSame([null], array_values(app(SystemHealth::class)->processes()));
    }

    // Not faked: asks Windows for the real process list. The test database
    // is on this machine, so XAMPP's mysqld.exe must be running.
    public function test_the_real_operating_system_process_list_shows_the_running_mysql_server(): void
    {
        if (PHP_OS_FAMILY !== 'Windows' || ! in_array(config('database.connections.mysql.host'), ['127.0.0.1', 'localhost'], true)) {
            $this->markTestSkipped('Only meaningful for XAMPP MySQL on this Windows machine.');
        }

        $this->assertSame(['mysqld.exe' => true], app(SystemHealth::class)->processes());

        config(['health.processes' => ['no-such-process-ccc.exe']]);
        $this->assertSame(['no-such-process-ccc.exe' => false], app(SystemHealth::class)->processes());
    }

    // ---------- health:check (all three together) ----------

    public function test_health_check_exits_0_when_everything_is_healthy(): void
    {
        $this->fakeProcessList(['mysqld.exe']);

        $this->artisan('health:check')
            ->expectsOutputToContain('Database (ping/echo): answering')
            ->expectsOutputToContain('Heartbeat: MISSING, no heartbeat recorded (not required')
            ->expectsOutputToContain('running')
            ->expectsOutputToContain('Healthy.')
            ->assertExitCode(0);
    }

    public function test_health_check_exits_1_and_logs_when_mysql_or_its_process_is_down(): void
    {
        Log::spy();

        $this->fakeProcessList(['httpd.exe']);
        $this->artisan('health:check')->expectsOutputToContain('NOT RUNNING')->expectsOutputToContain('UNHEALTHY')->assertExitCode(1);

        $this->fakeProcessList(['mysqld.exe']);
        $this->stopDatabase();
        $this->artisan('health:check')->expectsOutputToContain('NOT ANSWERING')->assertExitCode(1);

        Log::shouldHaveReceived('error')->twice()->withArgs(fn ($message) => $message === 'Health check failed.');
    }

    public function test_health_check_fails_on_a_delayed_heartbeat_only_when_one_is_required(): void
    {
        $this->fakeProcessList(['mysqld.exe']);
        app(SystemHealth::class)->recordHeartbeat();
        $this->travel(10)->minutes();

        $this->artisan('health:check')->expectsOutputToContain('DELAYED')->assertExitCode(0);

        config(['health.heartbeat.required' => true]);
        $this->artisan('health:check')->expectsOutputToContain('DELAYED')->assertExitCode(1);
    }

    public function test_health_check_output_contains_no_connection_settings(): void
    {
        $this->fakeProcessList(['mysqld.exe']);
        $this->stopDatabase();

        $this->withoutMockingConsoleOutput()->artisan('health:check');
        $output = \Illuminate\Support\Facades\Artisan::output();

        foreach (['SQLSTATE', 'port', config('database.connections.mysql.database'), config('database.connections.mysql.username')] as $hidden) {
            $this->assertStringNotContainsString((string) $hidden, $output);
        }
    }
}
