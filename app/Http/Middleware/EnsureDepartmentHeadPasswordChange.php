<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EnsureDepartmentHeadPasswordChange
{
    public function handle(Request $request, Closure $next)
    {
        if (! Auth::check()) {
            return $next($request);
        }

        $user = Auth::user();

        if (! $user || ! $user->isDepartmentHead() || ! $user->must_change_password) {
            return $next($request);
        }

        if ($request->routeIs('filament.admin.password-change') || $request->routeIs('filament.admin.password-change.store')) {
            return $next($request);
        }

        if ($request->routeIs('filament.admin.auth.*')) {
            return $next($request);
        }

        return redirect()->route('filament.admin.password-change');
    }
}
