<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @see https://laravel.com/docs/12.x/middleware#assigning-middleware-to-routes
 */
class SetApiLocale
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $previousLocale = app()->getLocale();
        $acceptLanguage = trim((string) $request->headers->get('Accept-Language'));
        $locale = $acceptLanguage !== ''
            ? ($request->getPreferredLanguage(['ar', 'en']) ?? 'ar')
            : 'ar';
        $request->attributes->set('api_locale', $locale);
        app()->setLocale($locale);

        try {
            return $next($request);
        } finally {
            app()->setLocale($previousLocale);
        }
    }
}
