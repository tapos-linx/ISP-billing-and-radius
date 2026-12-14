<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stage 23 fix-up 7: tenant isolation queries join cgnat_bindings to
 * subscribers on subscriber_id, so the table must be co-located with
 * subscribers on that column (a tenant-keyed distribution would force a
 * repartition join that Citus 12 rejects for this access path).
 */
return new class extends Migration
{
    public function up(): void
    {
        $distributed = DB::select("select 1 from pg_dist_partition where logicalrelid = 'cgnat_bindings'::regclass");

        if ($distributed === []) {
            return;
        }

        DB::statement("SELECT undistribute_table('cgnat_bindings')");
        DB::statement('ALTER TABLE cgnat_bindings DROP CONSTRAINT IF EXISTS cgnat_bindings_pkey');
        DB::statement('ALTER TABLE cgnat_bindings ADD PRIMARY KEY (id, subscriber_id)');
        DB::statement("SELECT create_distributed_table('cgnat_bindings', 'subscriber_id', colocate_with => 'subscribers')");
    }

    public function down(): void
    {
        DB::statement("SELECT undistribute_table('cgnat_bindings')");
        DB::statement('ALTER TABLE cgnat_bindings DROP CONSTRAINT IF EXISTS cgnat_bindings_pkey');
        DB::statement('ALTER TABLE cgnat_bindings ADD PRIMARY KEY (id, tenant_id)');
        DB::statement("SELECT create_distributed_table('cgnat_bindings', 'tenant_id')");
    }
};
