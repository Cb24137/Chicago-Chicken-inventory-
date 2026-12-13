<?php

/*
 * Runs CreateFirstAdmin::createAdministrator() (the part of
 * "php artisan admin:create-first" that writes to the database) in a separate
 * PHP process with its own database session. Used by
 * CreateFirstAdminConcurrencyTest to start two attempts at the same time.
 *
 * Usage: php create-first-admin-worker.php NAME EMAIL PASSWORD
 * Environment (all optional):
 *   ADMIN_WORKER_START_AT  microtime at which to start (so two workers start together)
 *   ADMIN_WORKER_PAUSE     path of a file; while it exists, the worker waits just
 *                          before inserting the user (holding the lock)
 *   ADMIN_WORKER_READY     path of a file the worker creates when it reaches that point
 * Prints JSON: {"result": "...", "seconds": ...}
 *
 * Refuses to run unless the database name ends in "_test" (the test passes
 * chicago_chicken_inventory_test in the environment).
 */

use App\Console\Commands\CreateFirstAdmin;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$base = dirname(__DIR__, 2);

require $base . '/vendor/autoload.php';
$app = require $base . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$connection = config('database.default');
$database = (string) config("database.connections.{$connection}.database");

if (! in_array($connection, ['mysql', 'mariadb'], true) || ! str_ends_with($database, '_test')) {
    fwrite(STDERR, "Refusing to run against \"{$database}\": only a database whose name ends in _test may be used.\n");
    exit(2);
}

[, $name, $email, $password] = $argv;

$pauseFile = (string) getenv('ADMIN_WORKER_PAUSE');
$readyFile = (string) getenv('ADMIN_WORKER_READY');

if ($pauseFile !== '') {
    DB::beforeExecuting(function (string $query) use ($pauseFile, $readyFile) {
        if (! str_starts_with(strtolower(ltrim($query)), 'insert into `users`')) {
            return;
        }

        if ($readyFile !== '') {
            touch($readyFile);
        }

        $deadline = microtime(true) + 30;

        while (file_exists($pauseFile) && microtime(true) < $deadline) {
            usleep(20000);
        }
    });
}

$startAt = (float) getenv('ADMIN_WORKER_START_AT');

while ($startAt > 0 && microtime(true) < $startAt) {
    usleep(200);
}

$started = microtime(true);
$result = $app->make(CreateFirstAdmin::class)->createAdministrator($name, $email, $password);

echo json_encode(['result' => $result, 'seconds' => round(microtime(true) - $started, 3)]);
