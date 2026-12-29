<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WP-08B Step 2: Create username-distributed `aaa_user_directory` lookup table
 * to eliminate 128-shard scatter-gather on RADIUS Q1/Q2/Q5 queries while
 * preserving strict tenant isolation via trusted NAS -> tenant_id binding and
 * forced PostgreSQL RLS.
 */
return new class extends Migration
{
    private const TABLE = 'aaa_user_directory';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table): void {
                $table->string('username', 64);
                $table->unsignedInteger('tenant_id');
                $table->uuid('subscriber_id');
                $table->string('status', 32)->default('active');
                $table->timestamps();

                // Citus 12.1 requires the distribution column (username) in every PK/UNIQUE.
                // (tenant_id, username) also guarantees at most one subscriber_id per tenant+username.
                $table->primary(['tenant_id', 'username']);
                $table->index(['tenant_id', 'subscriber_id'], 'idx_aaa_user_dir_tenant_subscriber');
            });
        }

        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $hasCitus = (bool) DB::scalar("SELECT EXISTS (SELECT 1 FROM pg_extension WHERE extname = 'citus')");
        if ($hasCitus) {
            $already = (bool) DB::scalar(
                'SELECT EXISTS (SELECT 1 FROM pg_dist_partition WHERE logicalrelid = ?::regclass)',
                [self::TABLE]
            );
            if (! $already) {
                DB::statement("SELECT create_distributed_table('aaa_user_directory', 'username', shard_count := 128)");
            }
            DB::statement("SET LOCAL citus.multi_shard_modify_mode = 'sequential'");
        }

        $hasRadius = (bool) DB::scalar("SELECT to_regrole('freeradius_app') IS NOT NULL");
        $hasApp = (bool) DB::scalar("SELECT to_regrole('isp_app') IS NOT NULL");
        $target = $hasApp ? 'isp_app' : 'PUBLIC';

        $predicate = <<<'SQL'
            current_setting('app.is_super_admin', true) = 'true'
            OR tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::bigint
            SQL;

        DB::statement('ALTER TABLE public.aaa_user_directory ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE public.aaa_user_directory FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS tenant_rls ON public.aaa_user_directory');
        DB::statement("CREATE POLICY tenant_rls ON public.aaa_user_directory FOR ALL TO {$target}
            USING ({$predicate}) WITH CHECK ({$predicate})");

        if ($hasRadius) {
            DB::statement('DROP POLICY IF EXISTS freeradius_aaa_access ON public.aaa_user_directory');
            DB::statement('CREATE POLICY freeradius_aaa_access ON public.aaa_user_directory
                FOR ALL TO freeradius_app USING (true) WITH CHECK (true)');
            DB::statement('GRANT SELECT ON TABLE public.aaa_user_directory TO freeradius_app');
        }

        // Idempotent, Citus-safe backfill from existing radcheck + subscribers rows.
        // Fetch both tables independently and join in PHP so Citus never rejects
        // casts between varchar/uuid distribution columns on co-located joins.
        if (Schema::hasTable('radcheck') && Schema::hasTable('subscribers')) {
            $now = now();
            $statuses = [];
            foreach (DB::table('subscribers')->select(['tenant_id', 'subscriber_id', 'status'])->cursor() as $sub) {
                $statuses[(int) $sub->tenant_id.':'.(string) $sub->subscriber_id] = (string) ($sub->status ?? 'active');
            }

            $rows = DB::select(<<<'SQL'
                SELECT DISTINCT ON (tenant_id, username)
                    username,
                    tenant_id,
                    subscriber_id::uuid AS subscriber_id
                FROM public.radcheck
                WHERE tenant_id > 0
                  AND username <> ''
                ORDER BY tenant_id, username, id ASC
                SQL);

            foreach ($rows as $row) {
                $key = (int) $row->tenant_id.':'.(string) $row->subscriber_id;
                DB::statement(
                    'INSERT INTO public.aaa_user_directory (username, tenant_id, subscriber_id, status, created_at, updated_at)
                     VALUES (?, ?, ?::uuid, ?, ?, ?)
                     ON CONFLICT (tenant_id, username) DO NOTHING',
                    [$row->username, (int) $row->tenant_id, (string) $row->subscriber_id, $statuses[$key] ?? 'active', $now, $now]
                );
            }
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            $hasCitus = (bool) DB::scalar("SELECT EXISTS (SELECT 1 FROM pg_extension WHERE extname = 'citus')");
            if ($hasCitus) {
                DB::statement("SET LOCAL citus.multi_shard_modify_mode = 'sequential'");
            }
        }

        Schema::dropIfExists(self::TABLE);
    }
};
