<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Allows only the listed roles, e.g. ->middleware('role:admin,staff')
class RoleMiddleware
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user) {
            return redirect()->route('login');
        }

        if (! in_array($user->role, $roles, true)) {
            // Suppliers who follow an internal link go back to their own dashboard
            if ($user->isSupplier() && $request->isMethod('GET')) {
                return redirect()
                    ->route('supplier.dashboard')
                    ->with('error', 'That page is only available to Chicago Chicken City staff.');
            }

            abort(403, 'Access denied.');
        }

        // A supplier account must be linked to a supplier record to see any orders
        if ($user->isSupplier() && ! $user->supplier_id) {
            abort(403, 'This supplier account is not linked to a supplier yet. Please contact the administrator.');
        }

        return $next($request);
    }
}
