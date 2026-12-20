<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Models\Subscriber;
use App\Services\Rbac\RbacService;
use App\Services\Support\CopilotToolRegistry;
use Filament\Widgets\Widget;
use Throwable;

class AiCopilotDrawerWidget extends Widget
{
    protected static string $view = 'filament.widgets.ai-copilot-drawer-widget';

    protected int|string|array $columnSpan = 'full';

    public string $subscriberQuery = '';

    public string $selectedTool = 'getSubscriberRadiusState';

    public ?array $diagnosticResult = null;

    public ?string $errorMessage = null;

    /**
     * Fail-closed role and tenant access gate for the NOC AI Copilot widget.
     */
    public static function canView(): bool
    {
        $user = auth()->user();
        if ($user === null) {
            return false;
        }

        $rbac = app(RbacService::class);
        $role = $rbac->normalizeRole($user->role);

        if ($role === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        if (! in_array($role, [
            RbacService::ROLE_TENANT_ADMIN,
            RbacService::ROLE_NOC_ENGINEER,
        ], true)) {
            return false;
        }

        return $user->tenant_id !== null;
    }

    public function runDiagnostics(CopilotToolRegistry $registry): void
    {
        abort_unless(self::canView(), 403);

        $this->errorMessage = null;
        $this->diagnosticResult = null;

        $target = trim($this->subscriberQuery);
        if ($target === '') {
            $this->errorMessage = 'Subscriber ID or Username is required to run AI diagnostics.';

            return;
        }

        $user = auth()->user();
        if ($user !== null && app(RbacService::class)->normalizeRole($user->role) !== RbacService::ROLE_SUPER_ADMIN) {
            $tenantId = $user->tenant_id;
            if ($tenantId === null) {
                abort(403, 'Tenant context is required.');
            }

            $owned = Subscriber::withoutGlobalScopes()
                ->where('tenant_id', (int) $tenantId)
                ->where(function ($query) use ($target): void {
                    $query->where('subscriber_id', $target)
                        ->orWhere('username', $target);
                })
                ->exists();

            if (! $owned) {
                $this->errorMessage = 'Subscriber not found within your tenant.';

                return;
            }
        }

        try {
            $params = [
                'subscriber_id' => $target,
                'username' => $target,
            ];

            $this->diagnosticResult = $registry->execute(
                toolName: $this->selectedTool,
                parameters: $params,
                subscriberId: $target,
            );
        } catch (Throwable $e) {
            $this->errorMessage = $e->getMessage();
        }
    }

    public function resetDiagnostics(): void
    {
        abort_unless(self::canView(), 403);

        $this->diagnosticResult = null;
        $this->errorMessage = null;
        $this->subscriberQuery = '';
    }
}
