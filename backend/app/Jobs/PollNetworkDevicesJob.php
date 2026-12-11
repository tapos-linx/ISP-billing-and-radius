<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Monitoring\DevicePollingService;
use App\Traits\InteractsWithTenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * P0-11: Scheduled Network Device Polling Worker Job
 */
class PollNetworkDevicesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, InteractsWithTenant, Queueable, SerializesModels;

    public function __construct(
        public int $tenantId
    ) {}

    public function handle(DevicePollingService $pollingService): array
    {
        $this->bindTenantContext();

        Log::info('PollNetworkDevicesJob starting network topology polling cycle...', ['tenant_id' => $this->tenantId]);
        $summary = $pollingService->pollAllDevices();
        Log::info('PollNetworkDevicesJob finished', array_merge($summary, ['tenant_id' => $this->tenantId]));

        return $summary;
    }
}
