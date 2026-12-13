<?php

/*
|--------------------------------------------------------------------------
| Availability checks (heartbeat, ping/echo, process monitoring)
|--------------------------------------------------------------------------
|
| Used by App\Services\Health\SystemHealth, the /up health page and the
| health:heartbeat and health:check commands (routes/console.php).
|
*/

return [

    'heartbeat' => [
        // Where the latest heartbeat is written (on the "local" disk, which
        // is storage/app/private and not part of the repository)
        'file' => 'health/heartbeat.json',

        // A heartbeat older than this is reported as delayed. The scheduler
        // sends one every minute, so three minutes allows two missed beats.
        'max_age_seconds' => (int) env('HEALTH_HEARTBEAT_MAX_AGE', 180),

        // Only when the scheduler really runs (Windows Task Scheduler or
        // `php artisan schedule:work`) should a missing or delayed heartbeat
        // make /up and health:check report a failure. XAMPP does not run the
        // scheduler by itself, so this is off by default.
        'required' => (bool) env('HEALTH_HEARTBEAT_REQUIRED', false),
    ],

    // Operating-system processes that must be running (checked with
    // "tasklist" on Windows and "ps" elsewhere). XAMPP's MySQL server runs as
    // mysqld.exe. Comma-separated in the environment.
    'processes' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'HEALTH_PROCESSES',
        PHP_OS_FAMILY === 'Windows' ? 'mysqld.exe' : 'mysqld'
    ))))),

];
