<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Payments\GatewayClientInterface;
use App\Contracts\Payments\PaymentProcessorInterface;
use App\Contracts\Payments\RemoteChannelGatewayInterface;
use App\Models\RawMaterialCategory;
use App\Models\Shift;
use App\Models\User;
use App\Observers\RawMaterialCategoryObserver;
use App\Observers\ShiftObserver;
use App\Observers\UserObserver;
use App\Services\Payment\GatewayClientRouter;
use App\Services\Payment\ManualPaymentProcessor;
use App\Services\Payment\MidtransCoreApiClient;
use App\Services\Payment\MidtransRemoteChannelClient;
use App\Services\Payment\RemoteChannelGatewayRouter;
use App\Services\Payment\SandboxGatewayClient;
use App\Services\Payment\SandboxRemoteChannelClient;
use App\Support\OutletContext;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Server;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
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

        // Phase 2 has one payment rail; phase 3 swaps in a gateway processor
        // without touching OrderCheckoutService.
        $this->app->bind(PaymentProcessorInterface::class, ManualPaymentProcessor::class);

        // Phase 3 gateway router: Midtrans Core API is available in every
        // environment; the offline sandbox adapter only outside production.
        $this->app->singleton(GatewayClientInterface::class, function ($app): GatewayClientInterface {
            $clients = [
                'midtrans' => $app->make(MidtransCoreApiClient::class),
            ];

            if ($app->environment(['local', 'testing', 'staging'])) {
                $clients['sandbox'] = $app->make(SandboxGatewayClient::class);
            }

            return new GatewayClientRouter($clients);
        });

        $this->app->singleton(RemoteChannelGatewayInterface::class, function ($app): RemoteChannelGatewayInterface {
            $clients = [
                'midtrans' => $app->make(MidtransRemoteChannelClient::class),
            ];

            if ($app->environment(['local', 'testing', 'staging'])) {
                $clients['sandbox'] = $app->make(SandboxRemoteChannelClient::class);
            }

            return new RemoteChannelGatewayRouter($clients);
        });

        /**
         * Request-scoped outlet context: one resolution per request/scope,
         * never shared across requests like a singleton would be.
         */
        $this->app->scoped(OutletContext::class);

        // Ops:health checks injected Redis connections directly so tests can
        // swap the factory while production uses Laravel's RedisManager.
        $this->app->alias('redis', RedisFactory::class);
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
     * Tier 3 (catalog-preview): Restricts live simulator / recipe preview
     *                       requests to 120 per minute per authenticated user,
     *                       instead of the generic api bucket.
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

        // Viewing and refreshing payment intents poll frequently (every 3s),
        // so their own pos-catalog cap is used instead of the generic api one.
        RateLimiter::for('api', function (Request $request): Limit {
            // These endpoints have their own, larger preview bucket. Returning
            // none here keeps the generic 60/min limit from capping them.
            if ($request->routeIs(
                'api.v1.backoffice.catalog.variants.recipe.preview',
                'api.v1.backoffice.catalog.modifier-simulations.store',
                'api.v1.backoffice.catalog.sales-channels.bulk-pricing.simulate',
                'api.v1.backoffice.offline-sync.issues.index',
                'api.v1.pos.catalog.channels',
                'api.v1.pos.catalog.categories',
                'api.v1.pos.catalog.index',
                'api.v1.pos.orders.quote',
                'api.v1.pos.orders.index',
                'api.v1.pos.orders.show',
                'api.v1.pos.shifts.current',
                'api.v1.pos.shifts.cash-movements.index',
                'api.v1.pos.shifts.z-report',
                'api.v1.pos.dining-areas.index',
                'api.v1.pos.open-bills.index',
                'api.v1.pos.open-bills.show',
                'api.v1.pos.open-bills.quote',
                'api.v1.pos.payment-intents.show',
                'api.v1.pos.payment-intents.refresh',
                'api.v1.pos.self-orders.index',
            )) {
                return Limit::none();
            }

            return Limit::perMinute(60)->by(
                $request->user()?->id ?: $request->ip()
            );
        });

        RateLimiter::for('catalog-preview', function (Request $request): Limit {
            return Limit::perMinute(120)->by(
                $request->user()?->id ?: $request->ip()
            );
        });

        // POS catalog reads are frequent (refresh, channel switch, filters),
        // so they get their own larger bucket instead of the generic api one.
        RateLimiter::for('pos-catalog', function (Request $request): Limit {
            return Limit::perMinute(120)->by(
                $request->user()?->id ?: $request->ip()
            );
        });

        // The sidebar badge polls every minute on every Back Office page, so
        // it must not consume the shared 60/min api budget.
        RateLimiter::for('offline-review-badge', function (Request $request): Limit {
            return Limit::perMinute(120)->by(
                $request->user()?->id ?: $request->ip()
            );
        });

        // CSV exports are heavy on Octane workers: cap them per user.
        RateLimiter::for('report-export', function (Request $request): Limit {
            return Limit::perMinute(10)->by($request->user()?->id ?: $request->ip());
        });

        // Public payment webhooks are signature-verified; the bucket is keyed
        // by provider + credential profile in URL (or default) + client IP.
        RateLimiter::for('payment-webhook', function (Request $request): Limit {
            $provider = (string) $request->route('provider');
            $profile = (string) ($request->route('profile') ?? 'default');

            return Limit::perMinute(300)->by('webhook:'.$provider.'|'.$profile.'|'.$request->ip());
        });

        RateLimiter::for('public-pay-read', function (Request $request): Limit {
            return Limit::perMinute(30)->by('public-pay-read|'.$request->ip());
        });

        RateLimiter::for('public-pay-initiate', function (Request $request): Limit {
            return Limit::perMinute(10)->by('public-pay-initiate|'.$request->ip());
        });

        RateLimiter::for('public-self-order-read', function (Request $request): Limit {
            return Limit::perMinute(60)->by('public-self-order-read|'.$request->ip());
        });

        RateLimiter::for('public-self-order-submit', function (Request $request): array {
            $tokenHash = hash('sha256', (string) $request->route('token'));

            return [
                Limit::perMinute(10)->by('public-self-order-submit|'.$tokenHash.'|'.$request->ip()),
                Limit::perMinute(30)->by('public-self-order-ip|'.$request->ip()),
            ];
        });

        RateLimiter::for('public-self-order-tracking', function (Request $request): Limit {
            return Limit::perMinute(30)->by('public-self-order-tracking|'.$request->ip());
        });

        RateLimiter::for('pin-verification', function (Request $request): array {
            $actor = $request->user()?->id ?: $request->ip();

            // Supervisor authorization (cash movements, X-Report): two caps,
            // one per requester+target account and one per requester, so a
            // cashier cannot spray attempts across many supervisor accounts.
            // Lowercasing is deliberate: the username lookup is case-sensitive, but the limiter must not split buckets by case.
            $targetUsername = Str::lower(trim((string) $request->input('approval_username', '')));
            $supervisorPin = $request->input('approval_pin');

            if ($targetUsername !== '' && $supervisorPin !== null) {
                return [
                    Limit::perMinute(5)->by('pin|'.$actor.'|'.$targetUsername),
                    Limit::perMinute(10)->by('pin-actor|'.$actor),
                ];
            }

            // Self PIN verification (lock screen / verify-pin) keeps its
            // original single bucket.
            if ($request->input('pin_code') !== null) {
                return [Limit::perMinute(5)->by('pin-self|'.$actor)];
            }

            return [Limit::none()];
        });
    }
}
