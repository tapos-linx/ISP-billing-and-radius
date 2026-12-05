<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Billing\DunningStateMachineInterface;
use App\Contracts\Billing\ProrataCalculatorInterface;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Payments\WebhookIdempotencyInterface;
use App\Services\Billing\DunningStateMachine;
use App\Services\Billing\ProrataCalculator;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Payments\WebhookIdempotencyService;
use App\Services\Tenant\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TenantContext::class);

        $this->app->bind(
            NotificationDispatcherInterface::class,
            NotificationDispatcher::class
        );

        $this->app->bind(
            WebhookIdempotencyInterface::class,
            WebhookIdempotencyService::class
        );

        $this->app->bind(
            DunningStateMachineInterface::class,
            DunningStateMachine::class
        );

        $this->app->bind(
            ProrataCalculatorInterface::class,
            ProrataCalculator::class
        );
    }

    public function boot(): void
    {
        if (request()->header('X-Forwarded-Proto') === 'https' || str_contains((string) request()->getHost(), 'trycloudflare.com')) {
            URL::forceScheme('https');
        }

        // General API rate limit: 120 requests/minute per user/IP
        RateLimiter::for('api', fn (Request $request): Limit => Limit::perMinute(120)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'guest')));

        // Authenticated API v1: 120 requests/minute per authenticated user
        RateLimiter::for('api-v1', fn (Request $request): Limit => Limit::perMinute(120)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'guest')));

        // MFS Webhooks: 240 requests/minute per gateway IP (high throughput for payment notifications)
        RateLimiter::for('mfs-webhook', fn (Request $request): Limit => Limit::perMinute(240)->by((string) ($request->ip() ?? 'mfs-gateway')));

        // Public endpoints (health, metrics, webhooks without auth): stricter limits
        RateLimiter::for('public-api', fn (Request $request): Limit => Limit::perMinute(60)->by($request->ip() ?? 'guest'));
        RateLimiter::for('public-webhook', fn (Request $request): Limit => Limit::perMinute(30)->by($request->ip() ?? 'guest'));
        RateLimiter::for('auth-endpoints', fn (Request $request): Limit => Limit::perMinute(10)->by($request->ip() ?? 'guest'));
        RateLimiter::for('ai-endpoints', fn (Request $request): Limit => Limit::perMinute(20)->by($request->ip() ?? 'guest'));
    }
}
