<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @see https://laravel.com/docs/12.x/middleware
 */
class EnsureStudent
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() === null) {
            abort(401);
        }

        if ($request->user()->role !== UserRole::STUDENT) {
            abort(403);
        }

        return $next($request);
    }
}
