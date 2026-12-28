<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    private const TABLES = [
        'payroll_runs',
        'payroll_run_items',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('payroll_runs')) {
            Schema::create('payroll_runs', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->uuid('run_id');
                $table->unsignedBigInteger('tenant_id');
                $table->smallInteger('period_year');
                $table->smallInteger('period_month');
                $table->string('status', 32)->default('posted');
                $table->decimal('total_base_salary_bdt', 15, 2)->default('0.00');
                $table->decimal('total_allowances_bdt', 15, 2)->default('0.00');
                $table->decimal('total_commission_bdt', 15, 2)->default('0.00');
                $table->decimal('total_fixed_deduction_bdt', 15, 2)->default('0.00');
                $table->decimal('total_advance_deduction_bdt', 15, 2)->default('0.00');
                $table->decimal('total_net_pay_bdt', 15, 2)->default('0.00');
                $table->integer('staff_count')->default(0);
                $table->uuid('journal_entry_id')->nullable();
                $table->unsignedBigInteger('generated_by');
                $table->timestamp('posted_at')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                // Citus-safe tenant_id-scoped indexes
                $table->unique(
                    ['tenant_id', 'period_year', 'period_month'],
                    'payroll_runs_tenant_period_unique'
                );
                $table->unique(
                    ['tenant_id', 'run_id'],
                    'payroll_runs_tenant_run_id_unique'
                );
                $table->index(
                    ['tenant_id', 'status', 'period_year', 'period_month'],
                    'payroll_runs_tenant_status_period_index'
                );
            });
        }

        if (! Schema::hasTable('payroll_run_items')) {
            Schema::create('payroll_run_items', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('tenant_id');
                $table->unsignedBigInteger('payroll_run_id');
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('salary_structure_id')->nullable();
                $table->decimal('base_salary_bdt', 15, 2)->default('0.00');
                $table->decimal('allowances_bdt', 15, 2)->default('0.00');
                $table->decimal('collection_commission_bdt', 15, 2)->default('0.00');
                $table->decimal('new_connection_commission_bdt', 15, 2)->default('0.00');
                $table->decimal('fixed_deduction_bdt', 15, 2)->default('0.00');
                $table->decimal('advance_deduction_bdt', 15, 2)->default('0.00');
                $table->decimal('gross_pay_bdt', 15, 2)->default('0.00');
                $table->decimal('net_pay_bdt', 15, 2)->default('0.00');
                $table->jsonb('metadata')->nullable();
                $table->timestamps();

                // Citus-safe tenant_id-scoped indexes
                $table->unique(
                    ['tenant_id', 'payroll_run_id', 'user_id'],
                    'payroll_run_items_tenant_run_user_unique'
                );
                $table->index(
                    ['tenant_id', 'user_id'],
                    'payroll_run_items_tenant_user_index'
                );
            });
        }

        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        if ($this->alreadyUpgraded()) {
            return;
        }

        $this->addCheckConstraints();

        foreach (self::TABLES as $table) {
            if ($this->isCitusTrackedTable($table)) {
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
            foreach (self::TABLES as $table) {
                if (! Schema::hasTable($table)) {
                    return false;
                }
            }

            foreach ([
                'payroll_runs_period_year_check',
                'payroll_runs_period_month_check',
                'payroll_runs_status_check',
                'payroll_runs_totals_non_negative',
                'payroll_run_items_amounts_non_negative',
            ] as $name) {
                if (! DB::scalar('SELECT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = ?)', [$name])) {
                    return false;
                }
            }

            foreach (self::TABLES as $table) {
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
        foreach (array_reverse(self::TABLES) as $table) {
            if (DB::connection()->getDriverName() === 'pgsql' && Schema::hasTable($table) && ! $this->isCitusTrackedTable($table)) {
                $quoted = '"'.$table.'"';
                DB::statement("DROP POLICY IF EXISTS tenant_rls ON {$quoted}");
                DB::statement("ALTER TABLE {$quoted} NO FORCE ROW LEVEL SECURITY");
                DB::statement("ALTER TABLE {$quoted} DISABLE ROW LEVEL SECURITY");
            }

            Schema::dropIfExists($table);
        }
    }

    private function addCheckConstraints(): void
    {
        $constraints = [
            'payroll_runs' => [
                'payroll_runs_period_year_check' => 'CHECK (period_year >= 2000 AND period_year <= 2100)',
                'payroll_runs_period_month_check' => 'CHECK (period_month >= 1 AND period_month <= 12)',
                'payroll_runs_status_check' => "CHECK (status IN ('draft', 'posted', 'paid', 'cancelled'))",
                'payroll_runs_totals_non_negative' => 'CHECK (total_base_salary_bdt >= 0 AND total_allowances_bdt >= 0 AND total_commission_bdt >= 0 AND total_fixed_deduction_bdt >= 0 AND total_advance_deduction_bdt >= 0 AND total_net_pay_bdt >= 0 AND staff_count >= 0)',
            ],
            'payroll_run_items' => [
                'payroll_run_items_amounts_non_negative' => 'CHECK (base_salary_bdt >= 0 AND allowances_bdt >= 0 AND collection_commission_bdt >= 0 AND new_connection_commission_bdt >= 0 AND fixed_deduction_bdt >= 0 AND advance_deduction_bdt >= 0 AND gross_pay_bdt >= 0 AND net_pay_bdt >= 0)',
            ],
        ];

        foreach ($constraints as $table => $tableConstraints) {
            foreach ($tableConstraints as $name => $expression) {
                DB::statement("ALTER TABLE \"{$table}\" DROP CONSTRAINT IF EXISTS \"{$name}\"");
                DB::statement("ALTER TABLE \"{$table}\" ADD CONSTRAINT \"{$name}\" {$expression}");
            }
        }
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
