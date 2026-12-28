<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    private const RLS_TABLES = [
        'pops',
        'olts',
        'splitters',
        'fiber_paths',
    ];

    public function up(): void
    {
        if ($this->alreadyUpgraded()) {
            return;
        }

        if (! Schema::hasTable('pops')) {
            Schema::create('pops', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->uuid('pop_id');
                $table->unsignedBigInteger('tenant_id');
                $table->string('code', 64);
                $table->string('name', 160);
                $table->unsignedBigInteger('zone_id')->nullable();
                $table->text('address')->nullable();
                $table->decimal('latitude', 10, 7)->nullable();
                $table->decimal('longitude', 10, 7)->nullable();
                $table->string('status', 32)->default('active');
                $table->text('notes')->nullable();
                $table->jsonb('metadata')->nullable();
                $table->timestamps();

                // Citus-safe tenant_id-scoped indexes
                $table->unique(['tenant_id', 'code'], 'pops_tenant_code_unique');
                $table->unique(['tenant_id', 'pop_id'], 'pops_tenant_pop_id_unique');
                $table->index(['tenant_id', 'status'], 'pops_tenant_status_index');
                $table->index(['tenant_id', 'zone_id'], 'pops_tenant_zone_index');
                $table->index(['tenant_id', 'latitude', 'longitude'], 'pops_tenant_coords_index');
            });
        }

        if (Schema::hasTable('olts')) {
            Schema::table('olts', function (Blueprint $table): void {
                if (! Schema::hasColumn('olts', 'pop_id')) {
                    $table->unsignedBigInteger('pop_id')->nullable();
                }
                if (! Schema::hasColumn('olts', 'latitude')) {
                    $table->decimal('latitude', 10, 7)->nullable();
                }
                if (! Schema::hasColumn('olts', 'longitude')) {
                    $table->decimal('longitude', 10, 7)->nullable();
                }
                if (! Schema::hasColumn('olts', 'total_pon_ports')) {
                    $table->unsignedSmallInteger('total_pon_ports')->default(8);
                }
            });

            $this->ensureIndex('olts', 'olts_tenant_pop_id_index', ['tenant_id', 'pop_id']);
            $this->ensureIndex('olts', 'olts_tenant_status_index', ['tenant_id', 'status']);
            $this->ensureIndex('olts', 'olts_tenant_coords_index', ['tenant_id', 'latitude', 'longitude']);
        }

        if (! Schema::hasTable('splitters')) {
            Schema::create('splitters', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->uuid('splitter_id');
                $table->unsignedBigInteger('tenant_id');
                $table->unsignedBigInteger('olt_record_id');
                $table->string('pon_port', 32)->nullable();
                $table->unsignedBigInteger('distribution_box_id')->nullable();
                $table->string('code', 64);
                $table->string('name', 160);
                $table->string('split_ratio', 16)->default('1:8');
                $table->unsignedSmallInteger('total_ports')->default(8);
                $table->unsignedSmallInteger('used_ports')->default(0);
                $table->decimal('latitude', 10, 7)->nullable();
                $table->decimal('longitude', 10, 7)->nullable();
                $table->string('status', 32)->default('active');
                $table->jsonb('metadata')->nullable();
                $table->timestamps();

                // Citus-safe tenant_id-scoped indexes
                $table->unique(['tenant_id', 'code'], 'splitters_tenant_code_unique');
                $table->unique(['tenant_id', 'splitter_id'], 'splitters_tenant_splitter_id_unique');
                $table->index(['tenant_id', 'olt_record_id', 'pon_port'], 'splitters_tenant_olt_pon_index');
                $table->index(['tenant_id', 'distribution_box_id'], 'splitters_tenant_box_index');
                $table->index(['tenant_id', 'status'], 'splitters_tenant_status_index');
                $table->index(['tenant_id', 'latitude', 'longitude'], 'splitters_tenant_coords_index');
            });
        }

        if (! Schema::hasTable('fiber_paths')) {
            Schema::create('fiber_paths', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->uuid('fiber_path_id');
                $table->unsignedBigInteger('tenant_id');
                $table->string('code', 64);
                $table->string('name', 160);
                $table->string('path_type', 32)->default('feeder');
                $table->string('source_type', 32);
                $table->unsignedBigInteger('source_id');
                $table->string('target_type', 32);
                $table->unsignedBigInteger('target_id');
                $table->jsonb('geometry');
                $table->decimal('length_meters', 12, 2)->nullable();
                $table->unsignedSmallInteger('fiber_cores')->nullable();
                $table->string('status', 32)->default('active');
                $table->jsonb('metadata')->nullable();
                $table->timestamps();

                // Citus-safe tenant_id-scoped indexes
                $table->unique(['tenant_id', 'code'], 'fiber_paths_tenant_code_unique');
                $table->unique(['tenant_id', 'fiber_path_id'], 'fiber_paths_tenant_path_id_unique');
                $table->index(['tenant_id', 'path_type', 'status'], 'fiber_paths_tenant_type_status_index');
                $table->index(['tenant_id', 'source_type', 'source_id'], 'fiber_paths_tenant_source_index');
                $table->index(['tenant_id', 'target_type', 'target_id'], 'fiber_paths_tenant_target_index');
            });
        }

        if (Schema::hasTable('subscribers')) {
            Schema::table('subscribers', function (Blueprint $table): void {
                if (! Schema::hasColumn('subscribers', 'olt_record_id')) {
                    $table->unsignedBigInteger('olt_record_id')->nullable();
                }
                if (! Schema::hasColumn('subscribers', 'splitter_id')) {
                    $table->unsignedBigInteger('splitter_id')->nullable();
                }
                if (! Schema::hasColumn('subscribers', 'latitude')) {
                    $table->decimal('latitude', 10, 7)->nullable();
                }
                if (! Schema::hasColumn('subscribers', 'longitude')) {
                    $table->decimal('longitude', 10, 7)->nullable();
                }
            });

            $this->ensureIndex('subscribers', 'subscribers_tenant_olt_record_id_index', ['tenant_id', 'olt_record_id']);
            $this->ensureIndex('subscribers', 'subscribers_tenant_splitter_id_index', ['tenant_id', 'splitter_id']);
            $this->ensureIndex('subscribers', 'subscribers_tenant_coords_index', ['tenant_id', 'latitude', 'longitude']);
        }

        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $this->addCheckConstraints();

        foreach (self::RLS_TABLES as $table) {
            if (! Schema::hasTable($table) || $this->isCitusTrackedTable($table)) {
                continue;
            }

            $quoted = '"'.$table.'"';
            DB::statement("ALTER TABLE {$quoted} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$quoted} FORCE ROW LEVEL SECURITY");
            DB::statement("DROP POLICY IF EXISTS tenant_rls ON {$quoted}");
            DB::statement("CREATE POLICY tenant_rls ON {$quoted} FOR ALL USING (
                current_setting('app.is_super_admin', true) = 'true' OR (NULLIF(current_setting('app.current_tenant_id', true), '') IS NOT NULL AND tenant_id::bigint = NULLIF(current_setting('app.current_tenant_id', true), '')::bigint)
            ) WITH CHECK (
                current_setting('app.is_super_admin', true) = 'true' OR (NULLIF(current_setting('app.current_tenant_id', true), '') IS NOT NULL AND tenant_id::bigint = NULLIF(current_setting('app.current_tenant_id', true), '')::bigint)
            )");
        }
    }

    private function alreadyUpgraded(): bool
    {
        try {
            if (DB::connection()->getDriverName() !== 'pgsql') {
                return false;
            }

            foreach (self::RLS_TABLES as $table) {
                if (! Schema::hasTable($table)) {
                    return false;
                }
            }

            foreach (['pop_id', 'latitude', 'longitude', 'total_pon_ports'] as $column) {
                if (! Schema::hasColumn('olts', $column)) {
                    return false;
                }
            }

            foreach (['olt_record_id', 'splitter_id', 'latitude', 'longitude'] as $column) {
                if (! Schema::hasColumn('subscribers', $column)) {
                    return false;
                }
            }

            $indexes = [
                'olts' => ['olts_tenant_pop_id_index', 'olts_tenant_status_index', 'olts_tenant_coords_index'],
                'subscribers' => ['subscribers_tenant_olt_record_id_index', 'subscribers_tenant_splitter_id_index', 'subscribers_tenant_coords_index'],
            ];

            foreach ($indexes as $table => $names) {
                foreach ($names as $name) {
                    if (! DB::scalar('SELECT EXISTS (SELECT 1 FROM pg_indexes WHERE schemaname = ? AND tablename = ? AND indexname = ?)', ['public', $table, $name])) {
                        return false;
                    }
                }
            }

            foreach ([
                'pops_status_check',
                'pops_geo_bounds_check',
                'olts_geo_bounds_check',
                'olts_total_pon_ports_check',
                'splitters_status_check',
                'splitters_ports_check',
                'splitters_geo_bounds_check',
                'fiber_paths_type_check',
                'fiber_paths_source_type_check',
                'fiber_paths_target_type_check',
                'fiber_paths_status_check',
                'fiber_paths_metrics_check',
                'fiber_paths_geometry_check',
                'subscribers_geo_bounds_check',
            ] as $name) {
                if (! DB::scalar('SELECT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = ?)', [$name])) {
                    return false;
                }
            }

            foreach (self::RLS_TABLES as $table) {
                if ($this->isCitusTrackedTable($table)) {
                    continue;
                }

                $meta = DB::selectOne(
                    'SELECT relrowsecurity, relforcerowsecurity FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = ? AND c.relname = ?',
                    ['public', $table]
                );

                if (! $meta || ! $meta->relrowsecurity || ! $meta->relforcerowsecurity) {
                    return false;
                }

                if (! DB::scalar('SELECT EXISTS (SELECT 1 FROM pg_policies WHERE schemaname = ? AND tablename = ? AND policyname = ?)', ['public', $table, 'tenant_rls'])) {
                    return false;
                }
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('subscribers')) {
            $this->dropIndexIfExists('subscribers', 'subscribers_tenant_olt_record_id_index');
            $this->dropIndexIfExists('subscribers', 'subscribers_tenant_splitter_id_index');
            $this->dropIndexIfExists('subscribers', 'subscribers_tenant_coords_index');

            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('ALTER TABLE "subscribers" DROP CONSTRAINT IF EXISTS "subscribers_geo_bounds_check"');
            }

            Schema::table('subscribers', function (Blueprint $table): void {
                foreach (['olt_record_id', 'splitter_id', 'latitude', 'longitude'] as $column) {
                    if (Schema::hasColumn('subscribers', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        foreach (['fiber_paths', 'splitters'] as $table) {
            if (DB::connection()->getDriverName() === 'pgsql' && Schema::hasTable($table) && ! $this->isCitusTrackedTable($table)) {
                $quoted = '"'.$table.'"';
                DB::statement("DROP POLICY IF EXISTS tenant_rls ON {$quoted}");
                DB::statement("ALTER TABLE {$quoted} NO FORCE ROW LEVEL SECURITY");
                DB::statement("ALTER TABLE {$quoted} DISABLE ROW LEVEL SECURITY");
            }

            Schema::dropIfExists($table);
        }

        if (Schema::hasTable('olts')) {
            $this->dropIndexIfExists('olts', 'olts_tenant_pop_id_index');
            $this->dropIndexIfExists('olts', 'olts_tenant_status_index');
            $this->dropIndexIfExists('olts', 'olts_tenant_coords_index');

            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('ALTER TABLE "olts" DROP CONSTRAINT IF EXISTS "olts_geo_bounds_check"');
                DB::statement('ALTER TABLE "olts" DROP CONSTRAINT IF EXISTS "olts_total_pon_ports_check"');
            }

            Schema::table('olts', function (Blueprint $table): void {
                foreach (['pop_id', 'latitude', 'longitude', 'total_pon_ports'] as $column) {
                    if (Schema::hasColumn('olts', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (DB::connection()->getDriverName() === 'pgsql' && Schema::hasTable('pops') && ! $this->isCitusTrackedTable('pops')) {
            DB::statement('DROP POLICY IF EXISTS tenant_rls ON "pops"');
            DB::statement('ALTER TABLE "pops" NO FORCE ROW LEVEL SECURITY');
            DB::statement('ALTER TABLE "pops" DISABLE ROW LEVEL SECURITY');
        }

        Schema::dropIfExists('pops');
    }

    private function addCheckConstraints(): void
    {
        $constraints = [
            'pops' => [
                'pops_status_check' => "CHECK (status IN ('active', 'inactive', 'maintenance', 'outage'))",
                'pops_geo_bounds_check' => 'CHECK ((latitude IS NULL OR (latitude >= -90 AND latitude <= 90)) AND (longitude IS NULL OR (longitude >= -180 AND longitude <= 180)))',
            ],
            'olts' => [
                'olts_geo_bounds_check' => 'CHECK ((latitude IS NULL OR (latitude >= -90 AND latitude <= 90)) AND (longitude IS NULL OR (longitude >= -180 AND longitude <= 180)))',
                'olts_total_pon_ports_check' => 'CHECK (total_pon_ports >= 0)',
            ],
            'splitters' => [
                'splitters_status_check' => "CHECK (status IN ('active', 'inactive', 'maintenance', 'outage'))",
                'splitters_ports_check' => 'CHECK (total_ports >= 0 AND used_ports >= 0 AND used_ports <= total_ports)',
                'splitters_geo_bounds_check' => 'CHECK ((latitude IS NULL OR (latitude >= -90 AND latitude <= 90)) AND (longitude IS NULL OR (longitude >= -180 AND longitude <= 180)))',
            ],
            'fiber_paths' => [
                'fiber_paths_type_check' => "CHECK (path_type IN ('backbone', 'feeder', 'distribution', 'drop'))",
                'fiber_paths_source_type_check' => "CHECK (source_type IN ('pop', 'olt', 'splitter', 'box'))",
                'fiber_paths_target_type_check' => "CHECK (target_type IN ('pop', 'olt', 'splitter', 'box', 'subscriber'))",
                'fiber_paths_status_check' => "CHECK (status IN ('active', 'degraded', 'cut', 'maintenance', 'inactive'))",
                'fiber_paths_metrics_check' => 'CHECK ((length_meters IS NULL OR length_meters >= 0) AND (fiber_cores IS NULL OR fiber_cores >= 1))',
                'fiber_paths_geometry_check' => "CHECK (jsonb_typeof(geometry) = 'object' AND geometry->>'type' = 'LineString' AND jsonb_typeof(geometry->'coordinates') = 'array' AND jsonb_array_length(geometry->'coordinates') >= 2)",
            ],
            'subscribers' => [
                'subscribers_geo_bounds_check' => 'CHECK ((latitude IS NULL OR (latitude >= -90 AND latitude <= 90)) AND (longitude IS NULL OR (longitude >= -180 AND longitude <= 180)))',
            ],
        ];

        foreach ($constraints as $table => $tableConstraints) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($tableConstraints as $name => $expression) {
                DB::statement("ALTER TABLE \"{$table}\" DROP CONSTRAINT IF EXISTS \"{$name}\"");
                DB::statement("ALTER TABLE \"{$table}\" ADD CONSTRAINT \"{$name}\" {$expression}");
            }
        }
    }

    /**
     * @param  list<string>  $columns
     */
    private function ensureIndex(string $table, string $indexName, array $columns): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            $columnList = implode(', ', array_map(static fn (string $c): string => '"'.$c.'"', $columns));
            DB::statement("CREATE INDEX IF NOT EXISTS \"{$indexName}\" ON \"{$table}\" ({$columnList})");

            return;
        }

        Schema::table($table, function (Blueprint $table) use ($columns, $indexName): void {
            $table->index($columns, $indexName);
        });
    }

    private function dropIndexIfExists(string $table, string $indexName): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("DROP INDEX IF EXISTS \"{$indexName}\"");

            return;
        }

        Schema::table($table, function (Blueprint $table) use ($indexName): void {
            $table->dropIndex($indexName);
        });
    }

    private function isCitusTrackedTable(string $table): bool
    {
        try {
            $row = DB::selectOne(
                'SELECT 1 AS ok FROM pg_dist_partition WHERE logicalrelid::text = ?',
                [$table]
            );

            return $row !== null;
        } catch (Throwable) {
            return false;
        }
    }
};
