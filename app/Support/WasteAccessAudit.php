<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\WasteExpiryRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Throwable;

// Module 4 tactic S4 "audit": writes an audit entry when a signed-in user
// is refused (HTTP 403) on a waste route, whether the role check or the
// policy refused them. Called from the exception handler in bootstrap/app.php.
class WasteAccessAudit
{
    public static function recordDenial(Request $request, ?string $reason = null): void
    {
        $user = $request->user();
        $route = $request->route();

        if (! $user || ! $route || ! $request->routeIs('waste-expiry.*', 'admin.waste-audit.*')) {
            return;
        }

        $subject = $route->parameter('wasteExpiryRecord');

        try {
            AuditLog::record(
                $user,
                'denied',
                WasteExpiryRecord::class,
                $subject instanceof Model ? $subject->getKey() : $subject,
                description: trim("{$request->method()} /{$request->path()} ({$route->getName()}) refused. {$reason}")
            );
        } catch (Throwable $exception) {
            // The refusal itself must never be hidden by a logging problem
            report($exception);
        }
    }
}
