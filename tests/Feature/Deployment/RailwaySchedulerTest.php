<?php

namespace Tests\Feature\Deployment;

use Illuminate\Console\Scheduling\CacheSchedulingMutex;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * On Railway a separate "scheduler" service runs `php artisan schedule:work`.
 * It shares the MySQL database with the web service, but not its files.
 */
class RailwaySchedulerTest extends TestCase
{
    use RefreshDatabase;

    // The four scheduled tasks and when they run (Asia/Kuala_Lumpur time)
    private const SCHEDULES = [
        'health:heartbeat' => '* * * * *',
        'inventory:check-alerts' => '0 7 * * *',
        'model:prune' => '0 2 * * *',
        'waste:backup' => '30 2 * * *',
    ];

    private function event(string $command): Event
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event) => str_contains((string) $event->command, $command));

        $this->assertNotNull($event, "{$command} should be scheduled.");

        return $event;
    }

    public function test_the_existing_schedules_and_their_timing_are_unchanged(): void
    {
        $this->assertCount(count(self::SCHEDULES), app(Schedule::class)->events());

        foreach (self::SCHEDULES as $command => $expression) {
            $this->assertSame($expression, $this->event($command)->expression, "{$command} timing");
        }

        $this->assertStringContainsString('WasteExpiryRecord', (string) $this->event('model:prune')->command);
    }

    public function test_daily_tasks_run_at_malaysia_time(): void
    {
        $this->assertSame('Asia/Kuala_Lumpur', config('app.timezone'));

        $this->travelTo(Carbon::parse('2026-12-15 07:00:00', 'Asia/Kuala_Lumpur'));
        $this->assertTrue($this->event('inventory:check-alerts')->isDue($this->app));
        $this->assertFalse($this->event('model:prune')->isDue($this->app));

        $this->travelTo(Carbon::parse('2026-12-15 02:00:00', 'Asia/Kuala_Lumpur'));
        $this->assertTrue($this->event('model:prune')->isDue($this->app));
        $this->assertFalse($this->event('inventory:check-alerts')->isDue($this->app));

        $this->travelTo(Carbon::parse('2026-12-15 02:30:00', 'Asia/Kuala_Lumpur'));
        $this->assertTrue($this->event('waste:backup')->isDue($this->app));
        $this->assertTrue($this->event('health:heartbeat')->isDue($this->app));
    }

    public function test_every_task_runs_on_one_server_only(): void
    {
        foreach (array_keys(self::SCHEDULES) as $command) {
            $this->assertTrue($this->event($command)->onOneServer, "{$command} should use onOneServer()");
        }
    }

    public function test_the_database_cache_store_can_hold_scheduler_locks(): void
    {
        $this->assertTrue(Schema::hasTable('cache_locks'));
        $this->assertInstanceOf(LockProvider::class, Cache::store('database')->getStore());
    }

    public function test_a_second_scheduler_cannot_run_the_same_task_at_the_same_minute(): void
    {
        // As on Railway: CACHE_STORE=database (phpunit.xml uses the array store)
        config(['cache.default' => 'database']);

        $mutex = app(CacheSchedulingMutex::class);
        $event = $this->event('inventory:check-alerts');
        $time = Carbon::parse('2026-12-15 07:00:00', 'Asia/Kuala_Lumpur');

        $this->assertTrue($mutex->create($event, $time), 'The first scheduler takes the lock.');
        $this->assertFalse($mutex->create($event, $time), 'A second scheduler must not run the task again.');
        $this->assertTrue($mutex->exists($event, $time));

        // The lock is held in MySQL, which both Railway services share
        $this->assertSame(1, DB::table('cache_locks')->count());

        // Laravel keys the lock by hour and minute and releases it after an
        // hour, so the next day's 07:00 run takes the lock again
        $this->travelTo($time->copy()->addDay());
        $this->assertTrue($mutex->create($event, $time->copy()->addDay()));
    }

    public function test_the_up_page_does_not_need_the_scheduler_files_when_the_heartbeat_is_not_required(): void
    {
        // The web service never sees the scheduler's heartbeat file
        Storage::fake('local');
        config(['health.heartbeat.required' => false]);

        $this->get('/up')->assertOk();
    }

    public function test_heartbeat_required_defaults_to_false_and_can_be_set_from_the_environment(): void
    {
        $this->assertFalse($this->healthConfigWith('HEALTH_HEARTBEAT_REQUIRED', null)['heartbeat']['required']);
        $this->assertFalse($this->healthConfigWith('HEALTH_HEARTBEAT_REQUIRED', 'false')['heartbeat']['required']);
        $this->assertTrue($this->healthConfigWith('HEALTH_HEARTBEAT_REQUIRED', 'true')['heartbeat']['required']);
    }

    public function test_the_process_check_can_be_turned_off_where_mysql_runs_in_another_service(): void
    {
        $this->assertSame([], $this->healthConfigWith('HEALTH_PROCESSES', '(empty)')['processes']);
        $this->assertSame(['frankenphp', 'php'], $this->healthConfigWith('HEALTH_PROCESSES', 'frankenphp, php')['processes']);
        $this->assertNotEmpty($this->healthConfigWith('HEALTH_PROCESSES', null)['processes']);
    }

    // config/health.php as it would load with one environment variable set
    private function healthConfigWith(string $key, ?string $value): array
    {
        $previous = $_SERVER[$key] ?? null;
        unset($_SERVER[$key], $_ENV[$key]);

        if ($value !== null) {
            $_SERVER[$key] = $value;
        }

        try {
            return require config_path('health.php');
        } finally {
            unset($_SERVER[$key]);

            if ($previous !== null) {
                $_SERVER[$key] = $previous;
            }
        }
    }
}
