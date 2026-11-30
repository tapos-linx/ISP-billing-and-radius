<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(
            NotificationDispatcherInterface::class,
            NotificationDispatcher::class
        );
    }

    public function boot(): void
    {
        RateLimiter::for('api', fn (Request $request): Limit => Limit::perMinute(120)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'guest')));
        RateLimiter::for('api-v1', fn (Request $request): Limit => Limit::perMinute(120)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'guest')));
        RateLimiter::for('mfs-webhook', fn (Request $request): Limit => Limit::perMinute(240)->by((string) ($request->ip() ?? 'mfs-gateway')));
    }
}
