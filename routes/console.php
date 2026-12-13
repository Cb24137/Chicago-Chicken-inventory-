<?php

use App\Models\StorageAssignment;
use App\Models\WasteExpiryRecord;
use App\Services\AlertService;
use App\Services\Health\SystemHealth;
use App\Services\Storage\StorageBackup;
use App\Services\Storage\StorageMonitor;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Sends any low-stock and expiry alerts that are due. This also runs
// automatically on the first dashboard visit each day, because XAMPP
// does not run Laravel's scheduler.
Artisan::command('inventory:check-alerts', function (AlertService $alerts) {
    $sent = $alerts->runDailyChecks(force: true);
    $this->info("{$sent} notification(s) sent.");
})->purpose('Send low-stock and expiry alerts that are due');

// Every schedule below uses ->onOneServer(): before a task runs, the scheduler
// takes a lock in the cache (the "database" cache store, table cache_locks),
// so if two schedulers are running at once - for example the old and new
// containers during a Railway redeploy - each task still runs only once.
Schedule::command('inventory:check-alerts')->dailyAt('07:00')->onOneServer();

// ---------- Module 4: Waste & Expiry (tactic R3 "rollback / recovery") ----------

// Removes waste records that were deleted more than
// config('waste.prune_after_days') days ago. Until then they can be restored.
Schedule::command('model:prune', ['--model' => [WasteExpiryRecord::class]])->dailyAt('02:00')->onOneServer();

// Writes a dated copy of the database to storage/app/backups and keeps the
// newest few, so at most one day of records can be lost. XAMPP does not run
// Laravel's scheduler, so add "php artisan waste:backup" to Windows Task
// Scheduler (or run "php artisan schedule:work").
Artisan::command('waste:backup', function () {
    $connection = config('database.connections.' . config('database.default'));
    $directory = storage_path('app/backups');
    $file = $directory . DIRECTORY_SEPARATOR . 'backup-' . now()->format('Y-m-d-His') . '.sql';

    File::ensureDirectoryExists($directory);

    $result = Process::env(['MYSQL_PWD' => (string) ($connection['password'] ?? '')])->run([
        config('waste.backup.mysqldump'),
        '--host=' . $connection['host'],
        '--port=' . $connection['port'],
        '--user=' . $connection['username'],
        '--single-transaction',
        '--result-file=' . $file,
        $connection['database'],
    ]);

    if ($result->failed() || ! File::exists($file) || File::size($file) === 0) {
        File::delete($file);
        $this->error('Backup failed: ' . trim($result->errorOutput() ?: 'mysqldump wrote nothing.'));

        return 1;
    }

    // Keep only the newest backups
    collect(File::glob($directory . DIRECTORY_SEPARATOR . 'backup-*.sql'))
        ->sortDesc()
        ->slice((int) config('waste.backup.keep'))
        ->each(fn (string $old) => File::delete($old));

    $this->info('Backup written to ' . $file . ' (' . number_format(File::size($file) / 1024, 1) . ' KB).');

    return 0;
})->purpose('Back up the database (kept in storage/app/backups)');

// Skipped when WASTE_BACKUP_ENABLED=false (config('waste.backup.enabled')),
// e.g. on Railway, where Railway-managed MySQL backups are used instead and
// a file written here would be lost on the next deploy. On by default.
Schedule::command('waste:backup')->dailyAt('02:30')->onOneServer()
    ->when(fn () => (bool) config('waste.backup.enabled'));

// ---------- Availability (heartbeat, ping/echo, process monitoring) ----------

// Heartbeat: sent every minute by the scheduler. XAMPP does not run the
// scheduler by itself: use Windows Task Scheduler (php artisan schedule:run
// every minute) or keep `php artisan schedule:work` open.
Artisan::command('health:heartbeat', function (SystemHealth $health) {
    $beat = $health->recordHeartbeat();
    $this->info("Heartbeat recorded at {$beat['beat_at']}; database " . ($beat['database_ok'] ? 'answering' : 'NOT answering') . '.');

    return $beat['database_ok'] ? 0 : 1;
})->purpose('Record a heartbeat (run every minute by the scheduler)');

Schedule::command('health:heartbeat')->everyMinute()->onOneServer();

// Ping/echo, heartbeat age and the MySQL process. Exit code 0 when healthy,
// 1 otherwise, so Windows Task Scheduler or another monitor can react.
Artisan::command('health:check', function (SystemHealth $health) {
    $report = $health->report();
    $heartbeat = $report['heartbeat'];

    $this->line('Application: running');
    $this->line('Database (ping/echo): ' . ($report['database']['ok'] ? "answering in {$report['database']['milliseconds']} ms" : 'NOT ANSWERING'));
    $this->line('Heartbeat: ' . match ($heartbeat['status']) {
        'ok' => "ok, last beat {$heartbeat['age_seconds']} s ago",
        'failing' => "last beat {$heartbeat['age_seconds']} s ago reported the database NOT answering",
        'delayed' => "DELAYED, last beat {$heartbeat['age_seconds']} s ago",
        default => 'MISSING, no heartbeat recorded',
    } . ($report['heartbeat_required'] ? '' : ' (not required: scheduler not expected to run)'));

    foreach ($report['processes'] as $name => $running) {
        $this->line("Process {$name}: " . match ($running) {
            true => 'running',
            false => 'NOT RUNNING',
            null => 'unknown (process list unavailable)',
        });
    }

    if ($health->healthy($report)) {
        $this->info('Healthy.');

        return 0;
    }

    Log::error('Health check failed.', $report);
    $this->error('UNHEALTHY: see the lines above. Start MySQL from the XAMPP Control Panel if it is stopped.');

    return 1;
})->purpose('Check the database, heartbeat and MySQL process (exit code 1 when unhealthy)');

// ---------- Module 3: storage backup, restore and consistency ----------

Artisan::command('storage:backup {--reason=manual : Short label added to the file name}', function (StorageBackup $backups) {
    $backup = $backups->create((string) $this->option('reason'));

    $this->info("Backup written: storage/app/private/{$backups->path($backup['file'])}");
    foreach ($backup['counts'] as $table => $count) {
        $this->line("  {$table}: {$count} rows");
    }
    $this->line("  checksum: {$backup['checksum']}");
})->purpose('Back up every storage record (locations, assignments, movements, temperature readings)');

Artisan::command('storage:verify-backup {file : Backup file name}', function (StorageBackup $backups) {
    $result = $backups->verify($this->argument('file'));

    if (! $result['ok']) {
        foreach ($result['problems'] as $problem) {
            $this->error($problem);
        }

        return 1;
    }

    $this->info("Backup from {$result['created_at']} is intact.");
    $this->table(['Table', 'Records added since backup (lost on restore)', 'Records missing now (restored)', 'Records changed since backup'],
        collect($backups->compare($this->argument('file')))->map(fn ($row, $table) => [$table, ...array_values($row)])->values()->all());

    return 0;
})->purpose('Check a storage backup and compare it with the current records');

Artisan::command('storage:restore {file : Backup file name} {--force : Do not ask for confirmation}', function (StorageBackup $backups) {
    $file = $this->argument('file');
    $verification = $backups->verify($file);

    if (! $verification['ok']) {
        foreach ($verification['problems'] as $problem) {
            $this->error($problem);
        }
        $this->error('Nothing was restored.');

        return 1;
    }

    $database = DB::connection()->getDatabaseName();
    $this->warn("This replaces EVERY storage record in the database \"{$database}\" with the backup from {$verification['created_at']}.");
    $this->warn('A checkpoint of the current records is saved first, so the restore can be undone.');

    if (! $this->option('force') && ! $this->confirm('Restore now?')) {
        $this->line('Nothing was restored.');

        return 1;
    }

    $report = $backups->restore($file);

    $this->info("Restored in {$report['seconds']} s. Records match the backup: " . ($report['verified'] ? 'yes' : 'NO'));
    $this->line("Data-loss window: changes made between {$report['data_loss_window']['from']} and {$report['data_loss_window']['to']} ({$report['data_loss_window']['seconds']} s) are not in the backup.");
    $this->line("Checkpoint of the state before the restore: {$report['checkpoint']}");
    $this->line("Consistency with Module 1 stock: {$report['consistency']['over_assigned']} over-assigned item(s), {$report['consistency']['invalid_assignments']} invalid assignment(s).");

    return $report['verified'] ? 0 : 1;
})->purpose('Restore every storage record from a verified backup');

Artisan::command('storage:check-consistency', function (StorageMonitor $monitor) {
    $issues = $monitor->consistency();

    foreach ($issues['over_assigned'] as $item) {
        $this->error("Over-assigned: {$item->item_name} has " . StorageAssignment::formatQuantity($item->assignedQuantity(), $item->unit)
            . ' assigned but only ' . StorageAssignment::formatQuantity($item->quantity, $item->unit) . ' in stock.');
    }

    foreach ($issues['invalid_assignments'] as $assignment) {
        $this->error("Invalid quantity: {$assignment->inventoryItem->item_name} in {$assignment->storageLocation->name} is recorded as "
            . StorageAssignment::formatQuantity($assignment->quantity, $assignment->inventoryItem->unit) . '.');
    }

    if ($issues['over_assigned']->isEmpty() && $issues['invalid_assignments']->isEmpty()) {
        $this->info('Storage records are consistent with Module 1 stock.');

        return 0;
    }

    $this->line('Fix each one with Correct Assignment (Storage > Monitoring), after a physical count.');

    return 1;
})->purpose('Compare storage assignments with Module 1 stock and the storage rules');
