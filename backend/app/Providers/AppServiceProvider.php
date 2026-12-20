<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\RawMaterialCategory;
use App\Models\Shift;
use App\Models\User;
use App\Observers\RawMaterialCategoryObserver;
use App\Observers\ShiftObserver;
use App\Observers\UserObserver;
use App\Support\OutletContext;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Server;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->register(RepositoryServiceProvider::class);

        /**
         * Request-scoped outlet context: one resolution per request/scope,
         * never shared across requests like a singleton would be.
         */
        $this->app->scoped(OutletContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        /**
         * Register model observers.
         */
        User::observe(UserObserver::class);
        Shift::observe(ShiftObserver::class);
        RawMaterialCategory::observe(RawMaterialCategoryObserver::class);

        /**
         * Configure application rate limiters.
         */
        $this->configureRateLimiting();

        /**
         * Disable API documentation routes in production.
         */
        if ($this->app->isProduction()) {
            Scramble::configure()->expose(false);
        }

        /**
         * Normalize the OpenAPI server URL so the exported spec is deterministic
         * across environments (no APP_URL dependency).
         */
        Scramble::afterOpenApiGenerated(function (OpenApi $openApi): void {
            $openApi->servers = [Server::make('/api')];
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * Tier 1 (auth-strict): Restricts authentication endpoints (e.g., login)
     *                       to 5 requests per minute per username + client IP,
     *                       plus a secondary cap of 30 requests per minute per
     *                       client IP so one IP cannot rotate usernames freely.
     *                       Different usernames or IPs have independent buckets.
     * Tier 2 (api):         Restricts standard Back Office API requests
     *                       to 60 requests per minute per authenticated user or IP.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('auth-strict', function (Request $request): array {
            $username = Str::lower(trim((string) $request->input('username', '')));

            return [
                Limit::perMinute(5)->by('login|'.$username.'|'.$request->ip()),
                Limit::perMinute(30)->by('login-ip|'.$request->ip()),
            ];
        });

        RateLimiter::for('api', function (Request $request): Limit {
            return Limit::perMinute(60)->by(
                $request->user()?->id ?: $request->ip()
            );
        });

        RateLimiter::for('pin-verification', function (Request $request): Limit {
            return Limit::perMinute(5)->by($request->user()?->id ?: $request->ip());
        });
    }
}
