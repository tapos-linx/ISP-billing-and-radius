<?php

declare(strict_types=1);

namespace Tests\Feature\Radius;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class TenantAwareAaaIdentityTest extends TestCase
{
    public function test_same_username_uses_only_the_packet_source_tenant_for_checks_replies_and_accounting(): void
    {
        $queries = file_get_contents(base_path('../infra/freeradius/queries.conf'));
        $stage = file_get_contents(base_path('../stage1/freeradius/mods-available/sql'));
        $this->assertIsString($queries);
        $this->assertIsString($stage);
        $this->assertTrue(str_contains($stage, $queries), 'Stage 1 and infra AAA queries diverged.');
        $this->assertFalse(str_contains($stage, '$INCLUDE'));
        $this->assertStringNotContainsString('%{NAS-IP-Address}', $queries);
        $this->assertStringNotContainsString('FROM subscribers', $queries);
        $this->assertStringContainsString('WHERE ${....session_match}', $queries);
        $this->assertStringContainsString('WHERE tenant_id = ${....tenant_lookup}', $queries);

        // Exercise the configured SQL against both tenants at once, independent of RLS.
        $flat = str_replace("\\\n", ' ', $queries);
        preg_match_all('/^(\\w+) = "([^"]*)"/m', $flat, $matches);
        $sql = array_combine($matches[1], $matches[2]);
        $this->assertSame('%{%{Packet-Src-IP-Address}:-%{Packet-Src-IPv6-Address}}', $sql['packet_source']);
        $fixtures = <<<'SQL'
            WITH nas(nasname, tenant_id) AS (VALUES
                ('192.0.2.1', 11), ('192.0.2.2', 22), ('192.0.2.3', 11), ('192.0.2.3', 22)
            ), aaa_user_directory(tenant_id, username, subscriber_id) AS (VALUES
                (11, 'shared', '00000000-0000-0000-0000-000000000011'::uuid),
                (22, 'shared', '00000000-0000-0000-0000-000000000022'::uuid)
            ), radcheck(id, tenant_id, username, attribute, value, op, subscriber_id) AS (VALUES
                (1, 11, 'shared', 'SSHA-Password', 'check11', ':=', '00000000-0000-0000-0000-000000000011'),
                (2, 22, 'shared', 'SSHA-Password', 'check22', ':=', '00000000-0000-0000-0000-000000000022')
            ), radreply(id, tenant_id, username, attribute, value, op, subscriber_id) AS (VALUES
                (1, 11, 'shared', 'Framed-Pool', 'pool11', ':=', '00000000-0000-0000-0000-000000000011'),
                (2, 22, 'shared', 'Framed-Pool', 'pool22', ':=', '00000000-0000-0000-0000-000000000022')
            ), radacct(tenant_id, nasipaddress, username, acctsessionid, acctuniqueid) AS (VALUES
                (11, '192.0.2.1', 'shared', 'same', 'same-unique'),
                (22, '192.0.2.2', 'shared', 'same', 'same-unique'),
                (22, '192.0.2.1', 'shared', 'same', 'same-unique'),
                (11, '192.0.2.2', 'shared', 'same', 'same-unique')
            )
            SQL;

        foreach ([1 => 11, 2 => 22, 3 => null, 4 => null] as $source => $tenant) {
            // Simulate FreeRADIUS authorize two-step resolution (sites-available/default):
            // Step 1: Resolve trusted tenant_id from Packet-Src-IP-Address -> nas.
            $resolvedTenantRows = DB::select($fixtures.' SELECT '.strtr($sql['tenant_lookup'], [
                '${packet_source}' => "192.0.2.$source",
            ]).' AS tenant_id');
            $resolvedTenant = $resolvedTenantRows[0]->tenant_id ?? null;

            // Step 2: Resolve subscriber_id from aaa_user_directory scoped to resolved tenant_id.
            $resolvedSub = '';
            if ($resolvedTenant !== null) {
                $subRows = DB::select(
                    $fixtures." SELECT d.subscriber_id::text AS subscriber_id FROM aaa_user_directory d WHERE d.tenant_id = ? AND d.username = 'shared' LIMIT 1",
                    [(int) $resolvedTenant]
                );
                $resolvedSub = (string) ($subRows[0]->subscriber_id ?? '');
            }

            // Step 3: Expand literal control attributes (failing closed to 0 / '' when missing).
            $expand = static fn (string $query) => strtr(
                str_replace('${tenant_lookup}', $sql['tenant_lookup'], $query),
                [
                    '%{%{control:Tmp-Integer-0}:-0}' => (string) ($resolvedTenant ?? 0),
                    '%{control:Tmp-String-0}' => $resolvedSub,
                    '${packet_source}' => "192.0.2.$source",
                    '${authcheck_table}' => 'radcheck',
                    '${authreply_table}' => 'radreply',
                    '%{SQL-User-Name}' => 'shared',
                    '%{Acct-Session-Id}' => 'same',
                    '%{Acct-Unique-Session-Id}' => 'same-unique',
                ]
            );
            foreach (['authorize_check_query' => 'check', 'authorize_reply_query' => 'pool'] as $key => $prefix) {
                $rows = DB::select($fixtures.' '.$expand($sql[$key]));
                $this->assertSame($tenant === null ? [] : [$prefix.$tenant], array_column($rows, 'value'));
            }
            $matches = DB::select($fixtures.' SELECT tenant_id FROM radacct WHERE '.$expand($sql['session_match']));
            $this->assertSame($tenant === null ? [] : [$tenant], array_column($matches, 'tenant_id'));
            $rows = DB::select($fixtures.' '.$expand($sql['account_identity']));
            $this->assertSame($tenant === null ? [] : [$tenant], array_column($rows, 'tenant_id'));
        }
    }
}
