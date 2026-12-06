<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->environment('local', 'testing')) {
            return $next($request);
        }

        if (trim((string) config('services.admin.password')) === '') {
            abort(503, 'Les écritures sont désactivées : APP_ADMIN_PASSWORD doit être configuré.');
        }

        if ($request->session()->get('admin_authenticated') !== true) {
            $request->session()->put('url.intended', $request->getRequestUri());

            return redirect()->route('admin.login');
        }

        return $next($request);
    }
}
