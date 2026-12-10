<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LoginController extends Controller
{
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

        if (Auth::attempt($credentials)) {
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
