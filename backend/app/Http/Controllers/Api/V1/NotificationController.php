<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\NotificationPreferenceRequest;
use App\Http\Requests\Api\V1\NotificationTemplateRequest;
use App\Models\NotificationPreference;
use App\Services\Notification\TemplateManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/**
 * Phase 3: Notification Management Controller
 *
 * Manages notification templates and per-subscriber preferences.
 */
class NotificationController extends Controller
{
    protected TemplateManager $templateManager;

    public function __construct(TemplateManager $templateManager)
    {
        $this->templateManager = $templateManager;
    }

    /**
     * List notification templates for the current tenant.
     */
    public function templatesIndex(): JsonResponse
    {
        $user = Auth::user();
        $tenantId = $user ? (int) $user->tenant_id : 0;

        $channel = request('channel');

        $templates = $this->templateManager->getTemplates($tenantId, $channel);

        return response()->json([
            'success' => true,
            'data' => $templates->map(function ($t) {
                return [
                    'id' => $t->id,
                    'channel' => $t->channel,
                    'code' => $t->code,
                    'subject' => $t->subject,
                    'body' => $t->body,
                    'variables' => $t->variables,
                    'is_active' => $t->is_active,
                ];
            }),
            'error' => null,
        ], 200);
    }

    /**
     * Create or update a notification template.
     */
    public function templatesStore(NotificationTemplateRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = Auth::user();
        $tenantId = $user ? (int) $user->tenant_id : 0;

        $template = $this->templateManager->saveTemplate(
            $tenantId,
            $validated['channel'],
            $validated['code'],
            $validated['body'],
            $validated['subject'] ?? null,
            $validated['variables'] ?? [],
            $validated['is_active'] ?? true
        );

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $template->id,
                'channel' => $template->channel,
                'code' => $template->code,
            ],
            'error' => null,
        ], 201);
    }

    /**
     * Delete a notification template.
     */
    public function templatesDestroy(string $channel, string $code): JsonResponse
    {
        $user = Auth::user();
        $tenantId = $user ? (int) $user->tenant_id : 0;

        $deleted = $this->templateManager->deleteTemplate($tenantId, $channel, $code);

        return response()->json([
            'success' => $deleted,
            'data' => null,
            'error' => $deleted ? null : 'Template not found',
        ], $deleted ? 200 : 404);
    }

    /**
     * List notification preferences for a subscriber.
     */
    public function preferencesIndex(string $subscriberId): JsonResponse
    {
        $user = Auth::user();
        $tenantId = $user ? (int) $user->tenant_id : 0;

        $preferences = NotificationPreference::where('tenant_id', $tenantId)
            ->where('subscriber_id', $subscriberId)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $preferences->map(function ($p) {
                return [
                    'channel' => $p->channel,
                    'enabled' => $p->enabled,
                    'priority' => $p->priority,
                    'quiet_hours' => $p->quiet_hours,
                    'conditions' => $p->conditions,
                ];
            }),
            'error' => null,
        ], 200);
    }

    /**
     * Create or update a notification preference.
     */
    public function preferencesStore(NotificationPreferenceRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = Auth::user();
        $tenantId = $user ? (int) $user->tenant_id : 0;

        $preference = NotificationPreference::updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'subscriber_id' => $validated['subscriber_id'],
                'channel' => $validated['channel'],
            ],
            [
                'enabled' => $validated['enabled'] ?? true,
                'priority' => $validated['priority'] ?? 100,
                'quiet_hours' => $validated['quiet_hours'] ?? null,
                'conditions' => $validated['conditions'] ?? null,
            ]
        );

        return response()->json([
            'success' => true,
            'data' => [
                'channel' => $preference->channel,
                'enabled' => $preference->enabled,
                'priority' => $preference->priority,
            ],
            'error' => null,
        ], 201);
    }

    /**
     * Get available channels for a subscriber based on preferences.
     */
    public function availableChannels(string $subscriberId): JsonResponse
    {
        $user = Auth::user();
        $tenantId = $user ? (int) $user->tenant_id : 0;

        $channels = $this->templateManager->getAvailableChannels($tenantId, $subscriberId);

        return response()->json([
            'success' => true,
            'data' => $channels,
            'error' => null,
        ], 200);
    }
}
