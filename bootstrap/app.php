<?php

use App\Http\Middleware\EnsureStudent;
use App\Http\Middleware\SetApiLocale;
use App\Exceptions\IdempotencyKeyReusedException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');

        $middleware->api(prepend: [SetApiLocale::class]);

        $middleware->alias([
            'student' => EnsureStudent::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->expectsJson()
                || $request->is('api')
                || $request->is('api/*'),
        );
        $exceptions->render(function (\Throwable $exception, Request $request) {
            if (! $request->is('api') && ! $request->is('api/*')) {
                return null;
            }

            app()->setLocale($request->attributes->get('api_locale', 'ar'));
            $headers = [];

            if ($exception instanceof IdempotencyKeyReusedException) {
                $status = 422;
                $code = 'idempotency_key_reused';
                $message = __('api.errors.idempotency_key_reused');
            } elseif ($exception instanceof ValidationException) {
                $status = 422;
                $code = 'validation_failed';
                $message = __('api.errors.validation_failed');
                $errors = $exception->errors();
            } elseif ($exception instanceof \Illuminate\Auth\AuthenticationException) {
                $status = 401;
                $code = 'unauthenticated';
                $message = __('api.errors.unauthenticated');
            } elseif ($exception instanceof \Illuminate\Auth\Access\AuthorizationException) {
                $status = 403;
                $code = 'forbidden';
                $message = __('api.errors.forbidden');
            } elseif ($exception instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
                $status = 404;
                $code = 'not_found';
                $message = __('api.errors.not_found');
            } elseif ($exception instanceof HttpExceptionInterface) {
                $status = $exception->getStatusCode();
                $headers = $exception->getHeaders();

                [$code, $message] = match ($status) {
                    401 => ['unauthenticated', __('api.errors.unauthenticated')],
                    403 => ['forbidden', __('api.errors.forbidden')],
                    404 => ['not_found', __('api.errors.not_found')],
                    422 => ['validation_failed', __('api.errors.validation_failed')],
                    429 => ['too_many_requests', __('api.errors.too_many_requests')],
                    default => ['server_error', __('api.errors.server_error')],
                };
            } else {
                $status = 500;
                $code = 'server_error';
                $message = __('api.errors.server_error');
            }

            $payload = ['code' => $code, 'message' => $message];

            if (isset($errors)) {
                $payload['errors'] = $errors;
            }

            return response()->json($payload, $status, $headers);
        });
    })->create();
