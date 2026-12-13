<?php

use App\Models\WasteExpiryRecord;
use App\Services\AlertService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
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

Schedule::command('inventory:check-alerts')->dailyAt('07:00');

// ---------- Module 4: Waste & Expiry (tactic R3 "rollback / recovery") ----------

// Removes waste records that were deleted more than
// config('waste.prune_after_days') days ago. Until then they can be restored.
Schedule::command('model:prune', ['--model' => [WasteExpiryRecord::class]])->dailyAt('02:00');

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

Schedule::command('waste:backup')->dailyAt('02:30');
