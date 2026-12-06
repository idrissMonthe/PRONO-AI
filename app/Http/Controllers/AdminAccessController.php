<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

class AdminAccessController extends Controller
{
    public function showLogin(): View
    {
        return view('admin.login', [
            'passwordConfigured' => trim((string) config('services.admin.password')) !== '',
        ]);
    }

    public function login(Request $request): RedirectResponse
    {
        $expected = (string) config('services.admin.password');
        if (trim($expected) === '') {
            abort(503, 'APP_ADMIN_PASSWORD doit être configuré pour activer les écritures.');
        }

        $key = 'admin-login:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            abort(429, 'Trop de tentatives. Réessayez dans une minute.');
        }

        $credentials = $request->validate(['password' => ['required', 'string', 'max:256']]);
        if (! hash_equals($expected, $credentials['password'])) {
            RateLimiter::hit($key, 60);

            return back()->withErrors(['password' => 'Mot de passe incorrect.']);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();
        $request->session()->put('admin_authenticated', true);

        $intended = (string) $request->session()->pull('url.intended', route('settings.index'));
        if (! str_starts_with($intended, '/') || str_starts_with($intended, '//')) {
            $intended = route('settings.index');
        }

        return redirect()->to($intended);
    }

    public function logout(Request $request): RedirectResponse
    {
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login');
    }
}
