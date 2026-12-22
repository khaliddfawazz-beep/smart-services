<?php

namespace App\Providers;

use App\Models\KnowledgeArticle;
use App\Observers\KnowledgeArticleObserver;
use App\Services\Dify\DifyClient;
use App\Services\Dify\DifyDocumentGateway;
use App\Services\Dify\DifyGateway;
use BezhanSalleh\LanguageSwitch\LanguageSwitch;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(DifyGateway::class, DifyClient::class);
        $this->app->singleton(DifyDocumentGateway::class, DifyClient::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (app()->environment('production')) {
            URL::forceScheme('https');
        }

        KnowledgeArticle::observe(KnowledgeArticleObserver::class);

        RateLimiter::for('api-register', fn (Request $request): Limit => Limit::perMinute(5)->by($request->ip()));
        RateLimiter::for('api-login', function (Request $request): Limit {
            $email = $request->input('email');
            $normalizedEmail = is_string($email) ? Str::lower(trim($email)) : '';
            return Limit::perMinute(5)->by($normalizedEmail.'|'.$request->ip());
        });
        RateLimiter::for(
            'service-request-create',
            fn (Request $request): Limit => Limit::perHour(10)->by((string) $request->user()->getAuthIdentifier()),
        );
        RateLimiter::for(
            'analysis-solved',
            fn (Request $request): Limit => Limit::perMinute(20)->by((string) $request->user()->getAuthIdentifier()),
        );
        RateLimiter::for('request-analyze', function (Request $request): array {
            $studentId = (string) $request->user()->getAuthIdentifier();

            return [
                Limit::perMinute((int) config('ai.analyze.rate_limits.per_minute', 6))->by($studentId.'|minute'),
                Limit::perHour((int) config('ai.analyze.rate_limits.per_hour', 30))->by($studentId.'|hour'),
            ];
        });
        RateLimiter::for(
            'attachment-upload',
            fn (Request $request): Limit => Limit::perHour(20)->by((string) $request->user()->getAuthIdentifier()),
        );
        RateLimiter::for(
            'api-profile-update',
            fn (Request $request): Limit => Limit::perMinute(10)->by((string) $request->user()->getAuthIdentifier()),
        );
        RateLimiter::for(
            'api-password-update',
            fn (Request $request): Limit => Limit::perMinute(5)->by((string) $request->user()->getAuthIdentifier()),
        );

        LanguageSwitch::configureUsing(function (LanguageSwitch $switch): void {
            $switch
                ->locales(['ar', 'en'])
                ->labels([
                    'ar' => 'العربية',
                    'en' => 'English',
                ])
                ->visible();
        });
    }
}
