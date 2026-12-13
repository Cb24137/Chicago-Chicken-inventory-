<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class LoginController extends Controller
{
    // Failed sign-ins allowed per email and IP address before a short lock
    private const MAX_ATTEMPTS = 5;
    private const DECAY_SECONDS = 60;

    public function showLoginForm()
    {
        return view('auth.login');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        // Limit repeated wrong passwords for one email from one address
        // (5 a minute), so passwords cannot be guessed by trial and error
        $throttleKey = Str::transliterate(Str::lower((string) $request->input('email')) . '|' . $request->ip());

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return back()->withErrors([
                'email' => "Too many sign-in attempts. Please try again in {$seconds} seconds.",
            ])->onlyInput('email');
        }

        if (Auth::attempt($credentials)) {
            RateLimiter::clear($throttleKey);

            $user = Auth::user();

            // Disabled accounts cannot sign in
            if (! $user->is_active) {
                Auth::logout();

                return back()->withErrors([
                    'email' => 'This account has been disabled. Please contact the administrator.',
                ])->onlyInput('email');
            }

            $request->session()->regenerate();

            // Each role opens its own dashboard. Suppliers only return to a
            // link inside the supplier portal, never to a staff page.
            if ($user->isSupplier()) {
                $intended = (string) $request->session()->pull('url.intended');
                $portal = url('/supplier');

                return redirect()->to(
                    $intended === $portal || str_starts_with($intended, $portal . '/')
                        ? $intended
                        : route('supplier.dashboard')
                );
            }

            return redirect()->intended('/dashboard');
        }

        RateLimiter::hit($throttleKey, self::DECAY_SECONDS);

        return back()->withErrors([
            'email' => 'Invalid email or password.',
        ])->onlyInput('email');
    }

    public function logout(Request $request)
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }
}
