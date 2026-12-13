<?php

namespace Tests\Feature\Deployment;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * Module 4's nightly waste:backup stays on by default (XAMPP), and can be
 * taken off the schedule with WASTE_BACKUP_ENABLED=false where Railway-managed
 * MySQL backups are used. The command itself keeps working when run by hand.
 *
 * mysqldump is faked and backups go to a temporary storage folder: no real
 * database is dumped and nothing is written to the project's storage folder.
 */
class WasteBackupScheduleTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ccc-backup-test-' . uniqid();
        File::ensureDirectoryExists($this->storage);
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    private function backupEvent(): Event
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event) => str_contains((string) $event->command, 'waste:backup'));

        $this->assertNotNull($event, 'waste:backup should still be defined in the schedule.');

        return $event;
    }

    // Commands the scheduler would start at this moment
    private function commandsRunAt(string $time): array
    {
        $this->travelTo(Carbon::parse($time, 'Asia/Kuala_Lumpur'));

        return collect(app(Schedule::class)->dueEvents($this->app))
            ->filter(fn (Event $event) => $event->filtersPass($this->app))
            ->map(fn (Event $event) => (string) $event->command)
            ->values()
            ->all();
    }

    // A fake mysqldump that writes a small file, as the real one would
    private function fakeMysqldump(): void
    {
        Process::fake(function (PendingProcess $process) {
            $resultFile = collect($process->command)->first(fn ($part) => str_starts_with($part, '--result-file='));
            file_put_contents(substr($resultFile, strlen('--result-file=')), "-- MySQL dump (fake)\n");

            return Process::result();
        });
    }

    public function test_the_backup_schedule_is_enabled_by_default(): void
    {
        $this->assertTrue($this->wasteConfigWith('WASTE_BACKUP_ENABLED', null)['backup']['enabled']);
        $this->assertTrue(config('waste.backup.enabled'));
        $this->assertTrue($this->backupEvent()->filtersPass($this->app));
    }

    public function test_the_environment_flag_turns_the_backup_schedule_on_or_off(): void
    {
        $this->assertFalse($this->wasteConfigWith('WASTE_BACKUP_ENABLED', 'false')['backup']['enabled']);
        $this->assertFalse($this->wasteConfigWith('WASTE_BACKUP_ENABLED', '0')['backup']['enabled']);
        $this->assertTrue($this->wasteConfigWith('WASTE_BACKUP_ENABLED', 'true')['backup']['enabled']);
    }

    public function test_the_backup_runs_at_0230_when_enabled(): void
    {
        config(['waste.backup.enabled' => true]);

        $commands = implode("\n", $this->commandsRunAt('2026-12-15 02:30:00'));

        $this->assertStringContainsString('waste:backup', $commands);
        $this->assertStringContainsString('health:heartbeat', $commands);
    }

    public function test_the_backup_is_not_run_by_the_scheduler_when_disabled(): void
    {
        config(['waste.backup.enabled' => false]);

        $this->assertFalse($this->backupEvent()->filtersPass($this->app));

        $commands = implode("\n", $this->commandsRunAt('2026-12-15 02:30:00'));
        $this->assertStringNotContainsString('waste:backup', $commands);
        // The other schedules are not affected
        $this->assertStringContainsString('health:heartbeat', $commands);
        $this->assertStringContainsString('model:prune', implode("\n", $this->commandsRunAt('2026-12-15 02:00:00')));
        $this->assertStringContainsString('inventory:check-alerts', implode("\n", $this->commandsRunAt('2026-12-15 07:00:00')));
    }

    public function test_the_backup_command_still_works_by_hand_and_keeps_the_newest_backups(): void
    {
        // Disabling the schedule does not disable the command itself
        config(['waste.backup.enabled' => false, 'waste.backup.keep' => 3]);
        $directory = storage_path('app/backups');
        File::ensureDirectoryExists($directory);

        foreach (['2026-12-01-023000', '2026-12-02-023000', '2026-12-03-023000'] as $stamp) {
            File::put($directory . DIRECTORY_SEPARATOR . "backup-{$stamp}.sql", '-- old');
        }

        $this->fakeMysqldump();

        $this->artisan('waste:backup')
            ->expectsOutputToContain('Backup written to')
            ->assertSuccessful();

        Process::assertRan(function (PendingProcess $process) {
            $command = $process->command;

            return $command[0] === config('waste.backup.mysqldump')
                && in_array('--single-transaction', $command, true)
                && in_array(config('database.connections.mysql.database'), $command, true)
                // the password is passed in the environment, never on the command line
                && ! collect($command)->contains(fn ($part) => str_contains($part, 'password'));
        });

        $backups = collect(File::glob($directory . DIRECTORY_SEPARATOR . 'backup-*.sql'))->map(fn ($file) => basename($file))->sort()->values();

        $this->assertCount(3, $backups);
        $this->assertNotContains('backup-2026-12-01-023000.sql', $backups);
        $this->assertContains('backup-2026-12-02-023000.sql', $backups);
    }

    public function test_a_failed_backup_reports_an_error_and_leaves_no_empty_file(): void
    {
        Process::fake(['*' => Process::result(output: '', errorOutput: 'mysqldump: Got error: 2002', exitCode: 2)]);

        $this->artisan('waste:backup')
            ->expectsOutputToContain('Backup failed')
            ->assertFailed();

        $this->assertSame([], File::glob(storage_path('app/backups') . DIRECTORY_SEPARATOR . 'backup-*.sql'));
    }

    // config/waste.php as it would load with one environment variable set
    private function wasteConfigWith(string $key, ?string $value): array
    {
        $previous = $_SERVER[$key] ?? null;
        unset($_SERVER[$key], $_ENV[$key]);

        if ($value !== null) {
            $_SERVER[$key] = $value;
        }

        try {
            return require config_path('waste.php');
        } finally {
            unset($_SERVER[$key]);

            if ($previous !== null) {
                $_SERVER[$key] = $previous;
            }
        }
    }
}
