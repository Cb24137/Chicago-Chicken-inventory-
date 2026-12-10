<?php

/*
 * Runs ONE request through the full Laravel HTTP stack (middleware, route
 * model binding, validation, controller) in a separate PHP process, so it
 * has its own database session. Used by PurchaseOrderConcurrencyTest to make
 * a second request commit while the test's own request is paused.
 *
 * Usage: php concurrent-request.php METHOD PATH USER_ID [PARAMS_JSON] [LOCK_WAIT_SECONDS]
 * Prints JSON: status, location, success and error flash messages, exception.
 *
 * Refuses to run unless the database name ends in "_test" (the test passes
 * chicago_chicken_inventory_test in the environment).
 */

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$base = dirname(__DIR__, 2);

require $base . '/vendor/autoload.php';
$app = require $base . '/bootstrap/app.php';

$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$connection = config('database.default');
$database = (string) config("database.connections.{$connection}.database");

if (! in_array($connection, ['mysql', 'mariadb'], true) || ! str_ends_with($database, '_test')) {
    fwrite(STDERR, "Refusing to run against \"{$database}\": only a database whose name ends in _test may be used.\n");
    exit(2);
}

[, $method, $path, $userId] = $argv;
$params = json_decode($argv[4] ?? '[]', true) ?: [];
$lockWaitSeconds = (int) ($argv[5] ?? 0);

// Optional: give up waiting for a row lock sooner than MySQL's default (50 s)
if ($lockWaitSeconds > 0) {
    DB::statement('SET SESSION innodb_lock_wait_timeout = ' . $lockWaitSeconds);
}

$request = Request::create($path, $method, $params);
$app->instance('request', $request);
$app['auth']->guard('web')->setUser(User::findOrFail($userId));

// Optional: start at an agreed moment (microtime), so two processes can send
// their requests in parallel without pausing inside the application
$startAt = (float) getenv('CONCURRENT_START_AT');

while ($startAt > 0 && microtime(true) < $startAt) {
    usleep(200);
}

$response = $kernel->handle($request);
$exception = $response->exception ?? null;

echo json_encode([
    'status' => $response->getStatusCode(),
    'location' => $response->headers->get('Location'),
    'success' => $app['session.store']->get('success'),
    'error' => $app['session.store']->get('error'),
    'errors' => $app['session.store']->get('errors')?->all(),
    'exception' => $exception ? get_class($exception) . ': ' . mb_substr($exception->getMessage(), 0, 300) : null,
    'connection_id' => DB::selectOne('SELECT CONNECTION_ID() AS id')->id,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

$kernel->terminate($request, $response);
