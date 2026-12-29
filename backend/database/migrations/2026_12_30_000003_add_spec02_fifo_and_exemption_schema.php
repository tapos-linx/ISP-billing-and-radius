<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('invoices') && ! Schema::hasColumn('invoices', 'paid_amount_bdt')) {
            Schema::table('invoices', function (Blueprint $table): void {
                $table->decimal('paid_amount_bdt', 14, 2)->default('0.00');
            });
        }

        if (Schema::hasTable('subscribers')) {
            Schema::table('subscribers', function (Blueprint $table): void {
                if (! Schema::hasColumn('subscribers', 'delinquency_exempt')) {
                    $table->boolean('delinquency_exempt')->default(false);
                }
                if (! Schema::hasColumn('subscribers', 'delinquency_exempt_reason')) {
                    $table->string('delinquency_exempt_reason', 255)->nullable();
                }
                if (! Schema::hasColumn('subscribers', 'delinquency_exempt_until')) {
                    $table->timestamp('delinquency_exempt_until')->nullable();
                }
                if (! Schema::hasColumn('subscribers', 'credit_balance_bdt')) {
                    $table->decimal('credit_balance_bdt', 14, 2)->default('0.00');
                }
            });
        }

        if (! Schema::hasTable('invoice_payment_allocations')) {
            Schema::create('invoice_payment_allocations', function (Blueprint $table): void {
                $table->uuid('id');
                $table->integer('tenant_id');
                $table->string('subscriber_id', 64);
                $table->uuid('invoice_id');
                $table->string('payment_reference', 128);
                $table->string('method', 32)->default('manual');
                $table->decimal('allocated_bdt', 14, 2);
                $table->decimal('overpayment_credit_bdt', 14, 2)->default('0.00');
                $table->timestamp('created_at')->useCurrent();

                $table->primary(['tenant_id', 'id']);
                $table->unique(['tenant_id', 'payment_reference', 'invoice_id'], 'uq_ipa_tenant_ref_invoice');
                $table->index(['tenant_id', 'subscriber_id', 'payment_reference'], 'idx_ipa_tenant_sub_ref');
            });
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            $hasCitus = DB::selectOne("SELECT 1 AS ok FROM pg_extension WHERE extname = 'citus'");
            if ($hasCitus !== null) {
                $alreadyDist = DB::selectOne(
                    "SELECT 1 AS ok FROM pg_dist_partition WHERE logicalrelid = 'public.invoice_payment_allocations'::regclass"
                );
                if ($alreadyDist === null) {
                    DB::statement("SELECT create_distributed_table('public.invoice_payment_allocations', 'tenant_id')");
                }
            }

            DB::statement('ALTER TABLE public.invoice_payment_allocations ENABLE ROW LEVEL SECURITY');
            DB::statement('ALTER TABLE public.invoice_payment_allocations FORCE ROW LEVEL SECURITY');

            $hasIspApp = DB::selectOne("SELECT 1 AS ok FROM pg_roles WHERE rolname = 'isp_app'");
            $roleClause = $hasIspApp !== null ? 'TO isp_app' : 'TO PUBLIC';

            DB::statement('DROP POLICY IF EXISTS tenant_rls ON public.invoice_payment_allocations');
            DB::statement(<<<SQL
                CREATE POLICY tenant_rls ON public.invoice_payment_allocations
                    AS PERMISSIVE
                    FOR ALL
                    {$roleClause}
                    USING (
                        current_setting('app.is_super_admin', true) = 'true'
                        OR tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::bigint
                    )
                    WITH CHECK (
                        current_setting('app.is_super_admin', true) = 'true'
                        OR tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::bigint
                    )
            SQL);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('invoice_payment_allocations')) {
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('DROP POLICY IF EXISTS tenant_rls ON public.invoice_payment_allocations');
            }
            Schema::dropIfExists('invoice_payment_allocations');
        }

        if (Schema::hasTable('subscribers')) {
            Schema::table('subscribers', function (Blueprint $table): void {
                foreach (['delinquency_exempt', 'delinquency_exempt_reason', 'delinquency_exempt_until', 'credit_balance_bdt'] as $col) {
                    if (Schema::hasColumn('subscribers', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('invoices') && Schema::hasColumn('invoices', 'paid_amount_bdt')) {
            Schema::table('invoices', function (Blueprint $table): void {
                $table->dropColumn('paid_amount_bdt');
            });
        }
    }
};
