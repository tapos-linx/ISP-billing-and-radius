<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Radius\RadiusCoaService;
use App\Traits\InteractsWithTenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class DispatchCoaDisconnectJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, InteractsWithTenant;

    public int $tries = 3;

    public int $timeout = 5;

    public function __construct(
        public string $username,
        public ?string $subscriberId = null,
        public int $tenantId
    ) {
        $this->onQueue('critical');
    }

    public function handle(RadiusCoaService $coaService): void
    {
        $this->bindTenantContext();

        try {
            $success = $coaService->disconnect($this->username, $this->subscriberId);
            Log::info("DispatchCoaDisconnectJob executed for {$this->username} (tenant {$this->tenantId}): ".($success ? 'SUCCESS' : 'FAILED'));
        } catch (Throwable $e) {
            Log::error("DispatchCoaDisconnectJob failed for {$this->username} (tenant {$this->tenantId}): {$e->getMessage()}");
            throw $e;
        }
    }
}
