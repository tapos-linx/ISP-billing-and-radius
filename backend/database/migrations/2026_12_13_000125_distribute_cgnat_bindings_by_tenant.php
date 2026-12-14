<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stage 23 fix-up 6: cgnat_bindings joins the distributed subscribers table in
 * tenant-isolation queries (CgnatBinding::whereHas('subscriber')). Citus
 * forbids direct local-to-distributed joins, so distribute cgnat_bindings by
 * tenant_id. Citus requires the distribution column inside the primary key,
 * so the PK becomes (id, tenant_id); the standalone UNIQUE on binding_id is
 * dropped because Citus only allows unique constraints that include the
 * partition column (binding_id uniqueness stays an application concern).
 */
return new class extends Migration
{
    public function up(): void
    {
        $distributed = DB::select("select 1 from pg_dist_partition where logicalrelid = 'cgnat_bindings'::regclass");

        if ($distributed !== []) {
            return;
        }

        DB::statement('ALTER TABLE cgnat_bindings DROP CONSTRAINT IF EXISTS cgnat_bindings_binding_id_unique');
        DB::statement('ALTER TABLE cgnat_bindings DROP CONSTRAINT IF EXISTS cgnat_bindings_pkey');
        DB::statement('ALTER TABLE cgnat_bindings ADD PRIMARY KEY (id, tenant_id)');
        DB::statement("SELECT create_distributed_table('cgnat_bindings', 'tenant_id')");
    }

    public function down(): void
    {
        DB::statement("SELECT undistribute_table('cgnat_bindings')");
        DB::statement('ALTER TABLE cgnat_bindings DROP CONSTRAINT IF EXISTS cgnat_bindings_pkey');
        DB::statement('ALTER TABLE cgnat_bindings ADD PRIMARY KEY (id)');
    }
};
