<?php

use App\Support\DatabaseFailure;
use App\Support\WasteAccessAudit;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\View\ViewException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {

        // Railway (and similar hosts) end HTTPS at a reverse proxy and pass the
        // request on as plain HTTP with X-Forwarded-Proto/Host/Port/For headers.
        // Trusting those headers makes route(), asset(), url() and redirects
        // use https:// on the public domain, and request()->ip() the real
        // visitor address. The app is only reachable through Railway's proxy,
        // so every proxy address is trusted. Locally there is no proxy and no
        // such headers, so nothing changes on XAMPP.
        $middleware->trustProxies(at: '*');

        // Register Admin Middleware
        $middleware->alias([
            'admin' => \App\Http\Middleware\AdminMiddleware::class,
            'role' => \App\Http\Middleware\RoleMiddleware::class,
            'active' => \App\Http\Middleware\EnsureAccountIsActive::class,
        ]);

    })
    ->withExceptions(function (Exceptions $exceptions) {

        // SS08: a database error raised while a page is being drawn (for
        // example by the layout's notification composer, on a page whose
        // controller does not query the database first, such as Add
        // Location) reaches this handler wrapped in a ViewException. Unwrap
        // it, so the database handlers below give the same safe response as
        // on every other page. Any other view error is left unchanged.
        $exceptions->map(function (ViewException $e) {
            $cause = $e;

            while ($cause instanceof ViewException && $cause->getPrevious() !== null) {
                $cause = $cause->getPrevious();
            }

            return $cause instanceof PDOException ? $cause : $e;
        });

        // Module 3 (storage pages and forms). Checked first. The error is
        // still logged as usual; this only decides what the user sees.
        // - Database unreachable or connection lost mid-request: the "database
        //   unavailable" page, without technical details even in debug mode.
        // - Any other database error while saving: back to the form with a
        //   plain message. The storage services run in transactions, so
        //   nothing was saved and the form can simply be submitted again.
        // PDOException covers QueryException and also the bare PDOException
        // Laravel rethrows when the connection dies inside a transaction (the
        // rollback then fails as well).
        $exceptions->render(function (PDOException $e, Request $request) {
            if (! $request->routeIs('storage-locations.*', 'storage.*')) {
                return null;
            }

            if (DatabaseFailure::unavailable($e)) {
                return response()->view('errors.database-unavailable', ['details' => null], 503);
            }

            if ($request->isMethod('GET') || $request->expectsJson()) {
                return null;
            }

            return back()->withInput()->with('error', DatabaseFailure::NOTHING_SAVED);
        });

        // MySQL is the only database. When XAMPP MySQL is stopped or the
        // .env database settings are wrong, show a clear message.
        $exceptions->render(function (QueryException $e) {
            if (! DatabaseFailure::cannotConnect($e)) {
                return null;
            }

            return response()->view('errors.database-unavailable', [
                'details' => config('app.debug') ? $e->getMessage() : null,
            ], 503);
        });

        // Module 4 (S4 audit): a signed-in user who is refused on a waste
        // route is written to the audit trail. Returning null keeps the
        // normal 403 response.
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if ($e->getStatusCode() === 403) {
                WasteAccessAudit::recordDenial($request, $e->getMessage());
            }

            return null;
        });

    })->create();
