<?php

declare(strict_types=1);

namespace App\Services\Network\Drivers;

use App\Contracts\Network\RouterDriverInterface;
use App\Models\Nas;
use App\Models\Subscriber;
use App\Models\Package;
use App\Models\BandwidthProfile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * @deprecated Use OltTr069Driver instead
 */
final class OltDriver implements RouterDriverInterface
{
    private function isDryRun(): bool
    {
        return (bool) Config::get('network.dry_run', true);
    }

    public function pushProfile(Subscriber $subscriber, Package $package): array
    {
        Log::warning('OltDriver is deprecated, use OltTr069Driver instead');
        return [
            'success' => false,
            'message' => 'OltDriver is deprecated. Use OltTr069Driver instead.',
        ];
    }

    public function disconnectSession(string $sessionId, array $context = []): array
    {
        Log::warning('OltDriver is deprecated, use OltTr069Driver instead');
        return [
            'success' => false,
            'message' => 'OltDriver is deprecated. Use OltTr069Driver instead.',
            'session_id' => $sessionId,
        ];
    }

    public function updateBandwidth(Subscriber $subscriber, BandwidthProfile $profile): array
    {
        Log::warning('OltDriver is deprecated, use OltTr069Driver instead');
        return [
            'success' => false,
            'message' => 'OltDriver is deprecated. Use OltTr069Driver instead.',
        ];
    }

    public function testConnection(): array
    {
        Log::warning('OltDriver is deprecated, use OltTr069Driver instead');
        return [
            'success' => false,
            'latency_ms' => 0,
            'message' => 'OltDriver is deprecated. Use OltTr069Driver instead.',
        ];
    }
}