<?php

declare(strict_types=1);

namespace App\Services\Radius;

use App\Models\Subscriber;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Support\Facades\DB;

final class ActiveSessionNasResolver
{
    public function resolve(Subscriber $subscriber): ?RadiusSessionTarget
    {
        $tenantId = (int) $subscriber->tenant_id;
        $subscriberId = (string) $subscriber->subscriber_id;
        $username = (string) $subscriber->username;
        if ($tenantId <= 0 || $subscriberId === '' || trim($username) === '') {
            return null;
        }

        return DB::transaction(function () use ($tenantId, $subscriberId, $username): ?RadiusSessionTarget {
            PostgresTenantGuc::set($tenantId);

            // Count before matching NAS so an unmapped second session still blocks dispatch.
            $sessions = DB::table('radacct')
                ->where('tenant_id', $tenantId)
                ->where('subscriber_id', $subscriberId)
                ->whereNull('acctstoptime')
                ->limit(2)->get(['username', 'nasipaddress', 'acctsessionid']);

            if ($sessions->count() !== 1) {
                return null;
            }

            $session = $sessions->sole();
            $ip = (string) $session->nasipaddress;
            $id = (string) $session->acctsessionid;
            if ($session->username !== $username || ! filter_var($ip, FILTER_VALIDATE_IP)
                || ! preg_match('/^[a-zA-Z0-9_.:@+\/-]{1,64}$/D', $id)) {
                return null;
            }

            $devices = DB::table('nas')->where('tenant_id', $tenantId)
                ->where('nasname', $ip)->limit(2)->pluck('id');

            return $devices->count() === 1
                ? new RadiusSessionTarget($tenantId, $subscriberId, (int) $devices->sole(), $ip, $id)
                : null;
        });
    }
}
