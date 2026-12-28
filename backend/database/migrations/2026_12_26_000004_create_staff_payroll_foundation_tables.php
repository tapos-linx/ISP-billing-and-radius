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
        'staff_salary_structures',
        'staff_commission_rules',
        'staff_advances',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('staff_salary_structures')) {
            Schema::create('staff_salary_structures', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('tenant_id');
                $table->unsignedBigInteger('user_id');
                $table->decimal('base_salary_bdt', 15, 2)->default('0.00');
                $table->decimal('house_rent_bdt', 15, 2)->default('0.00');
                $table->decimal('medical_allowance_bdt', 15, 2)->default('0.00');
                $table->decimal('conveyance_allowance_bdt', 15, 2)->default('0.00');
                $table->decimal('other_allowance_bdt', 15, 2)->default('0.00');
                $table->decimal('fixed_deduction_bdt', 15, 2)->default('0.00');
                $table->date('effective_from');
                $table->date('effective_to')->nullable();
                $table->boolean('is_active')->default(true);
                $table->text('notes')->nullable();
                $table->timestamps();

                // Citus-safe tenant_id-scoped indexes
                $table->unique(
                    ['tenant_id', 'user_id', 'effective_from'],
                    'staff_salary_structures_tenant_user_effective_unique'
                );
                $table->index(
                    ['tenant_id', 'user_id', 'is_active'],
                    'staff_salary_structures_tenant_user_active_index'
                );
                $table->index(
                    ['tenant_id', 'effective_from'],
                    'staff_salary_structures_tenant_effective_index'
                );
            });
        }

        if (! Schema::hasTable('staff_commission_rules')) {
            Schema::create('staff_commission_rules', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('tenant_id');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('rule_type', 32);
                $table->string('calculation_type', 16);
                $table->decimal('rate_percent', 6, 4)->nullable();
                $table->decimal('fixed_amount_bdt', 15, 2)->nullable();
                $table->decimal('min_amount_bdt', 15, 2)->nullable();
                $table->decimal('max_commission_bdt', 15, 2)->nullable();
                $table->date('effective_from');
                $table->date('effective_to')->nullable();
                $table->boolean('is_active')->default(true);
                $table->text('description')->nullable();
                $table->timestamps();

                // Citus-safe tenant_id-scoped indexes
                $table->index(
                    ['tenant_id', 'user_id', 'rule_type', 'is_active'],
                    'staff_commission_rules_tenant_user_type_active_index'
                );
                $table->index(
                    ['tenant_id', 'rule_type', 'is_active'],
                    'staff_commission_rules_tenant_type_active_index'
                );
                $table->index(
                    ['tenant_id', 'effective_from'],
                    'staff_commission_rules_tenant_effective_index'
                );
            });
        }

        if (! Schema::hasTable('staff_advances')) {
            Schema::create('staff_advances', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('tenant_id');
                $table->unsignedBigInteger('user_id');
                $table->decimal('amount_bdt', 15, 2);
                $table->decimal('repaid_amount_bdt', 15, 2)->default('0.00');
                $table->string('status', 32)->default('pending');
                $table->date('advance_date');
                $table->date('recovery_month')->nullable();
                $table->text('reason')->nullable();
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->unsignedBigInteger('disbursed_by')->nullable();
                $table->timestamp('disbursed_at')->nullable();
                $table->string('disbursement_reference', 100)->nullable();
                $table->text('rejection_reason')->nullable();
                $table->timestamps();

                // Citus-safe tenant_id-scoped indexes
                $table->index(
                    ['tenant_id', 'user_id', 'status'],
                    'staff_advances_tenant_user_status_index'
                );
                $table->index(
                    ['tenant_id', 'status', 'advance_date'],
                    'staff_advances_tenant_status_date_index'
                );
                $table->index(
                    ['tenant_id', 'recovery_month'],
                    'staff_advances_tenant_recovery_month_index'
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

            $constraintNames = [
                'staff_salary_structures_amounts_non_negative',
                'staff_salary_structures_effective_range',
                'staff_commission_rules_rule_type_check',
                'staff_commission_rules_calc_type_check',
                'staff_commission_rules_rate_percent_check',
                'staff_commission_rules_fixed_amount_check',
                'staff_commission_rules_thresholds_check',
                'staff_commission_rules_effective_range',
                'staff_advances_amount_positive_check',
                'staff_advances_repaid_non_negative_check',
                'staff_advances_status_check',
            ];

            foreach ($constraintNames as $name) {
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
            'staff_salary_structures' => [
                'staff_salary_structures_amounts_non_negative' => 'CHECK (base_salary_bdt >= 0 AND house_rent_bdt >= 0 AND medical_allowance_bdt >= 0 AND conveyance_allowance_bdt >= 0 AND other_allowance_bdt >= 0 AND fixed_deduction_bdt >= 0)',
                'staff_salary_structures_effective_range' => 'CHECK (effective_to IS NULL OR effective_to >= effective_from)',
            ],
            'staff_commission_rules' => [
                'staff_commission_rules_rule_type_check' => "CHECK (rule_type IN ('collection', 'new_connection'))",
                'staff_commission_rules_calc_type_check' => "CHECK (calculation_type IN ('percentage', 'fixed'))",
                'staff_commission_rules_rate_percent_check' => 'CHECK (rate_percent IS NULL OR (rate_percent >= 0 AND rate_percent <= 100))',
                'staff_commission_rules_fixed_amount_check' => 'CHECK (fixed_amount_bdt IS NULL OR fixed_amount_bdt >= 0)',
                'staff_commission_rules_thresholds_check' => 'CHECK ((min_amount_bdt IS NULL OR min_amount_bdt >= 0) AND (max_commission_bdt IS NULL OR max_commission_bdt >= 0))',
                'staff_commission_rules_effective_range' => 'CHECK (effective_to IS NULL OR effective_to >= effective_from)',
            ],
            'staff_advances' => [
                'staff_advances_amount_positive_check' => 'CHECK (amount_bdt > 0)',
                'staff_advances_repaid_non_negative_check' => 'CHECK (repaid_amount_bdt >= 0 AND repaid_amount_bdt <= amount_bdt)',
                'staff_advances_status_check' => "CHECK (status IN ('pending', 'approved', 'rejected', 'disbursed', 'repaid', 'cancelled'))",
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
