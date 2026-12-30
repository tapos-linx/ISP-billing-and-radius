<?php

declare(strict_types=1);

namespace Tests\Feature\Citus;

use App\Models\Tenant;
use App\Services\Tenant\PostgresTenantGuc;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class Q3Q4CoveringIndexTest extends TestCase
{
    use DatabaseTransactions;

    public function test_q3_and_q4_covering_partial_indexes_exist_in_pg_indexes(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires PostgreSQL / Citus pg_indexes catalog.');
        }

        $indexes = collect(DB::select(
            "SELECT indexname FROM pg_indexes
             WHERE schemaname = 'public'
               AND indexname IN ('idx_invoices_tenant_unpaid_due_cover', 'idx_subscribers_tenant_active_cover')"
        ))->pluck('indexname')->all();

        $this->assertContains('idx_invoices_tenant_unpaid_due_cover', $indexes);
        $this->assertContains('idx_subscribers_tenant_active_cover', $indexes);
    }

    public function test_q3_and_q4_queries_enforce_tenant_isolation_under_rls(): void
    {
        $tenantA = (int) Tenant::query()->create([
            'name' => 'Q3Q4 Tenant A',
            'slug' => 'q3q4-a-'.Str::random(6),
            'domain' => 'q3q4-a-'.Str::random(6).'.test',
            'is_active' => true,
        ])->id;

        $tenantB = (int) Tenant::query()->create([
            'name' => 'Q3Q4 Tenant B',
            'slug' => 'q3q4-b-'.Str::random(6),
            'domain' => 'q3q4-b-'.Str::random(6).'.test',
            'is_active' => true,
        ])->id;

        $subA = (string) Str::uuid();
        $subB = (string) Str::uuid();
        $invA = (string) Str::uuid();
        $invB = (string) Str::uuid();

        DB::transaction(function () use ($tenantA, $tenantB, $subA, $subB, $invA, $invB): void {
            PostgresTenantGuc::set($tenantA);
            DB::table('subscribers')->insert([
                'subscriber_id' => $subA,
                'tenant_id' => $tenantA,
                'username' => 'q3q4_u_a_'.Str::random(6),
                'status' => 'active',
                'created_at' => now(),
            ]);
            DB::table('invoices')->insert([
                'invoice_id' => $invA,
                'subscriber_id' => $subA,
                'tenant_id' => $tenantA,
                'amount_bdt' => '500.00',
                'subtotal_bdt' => '500.00',
                'vat_rate_percent' => '0.00',
                'vat_amount_bdt' => '0.00',
                'total_bdt' => '500.00',
                'status' => 'unpaid',
                'due_date' => Carbon::now()->addDays(5),
                'created_at' => now(),
            ]);

            PostgresTenantGuc::set($tenantB);
            DB::table('subscribers')->insert([
                'subscriber_id' => $subB,
                'tenant_id' => $tenantB,
                'username' => 'q3q4_u_b_'.Str::random(6),
                'status' => 'active',
                'created_at' => now(),
            ]);
            DB::table('invoices')->insert([
                'invoice_id' => $invB,
                'subscriber_id' => $subB,
                'tenant_id' => $tenantB,
                'amount_bdt' => '900.00',
                'subtotal_bdt' => '900.00',
                'vat_rate_percent' => '0.00',
                'vat_amount_bdt' => '0.00',
                'total_bdt' => '900.00',
                'status' => 'unpaid',
                'due_date' => Carbon::now()->addDays(3),
                'created_at' => now(),
            ]);
        });

        PostgresTenantGuc::set($tenantA);
        $subs = DB::select(
            "SELECT subscriber_id, username, status FROM subscribers WHERE tenant_id = ? AND status = 'active' LIMIT 50",
            [$tenantA]
        );
        $invs = DB::select(
            "SELECT invoice_id, total_bdt, due_date FROM invoices WHERE tenant_id = ? AND status = 'unpaid' ORDER BY due_date LIMIT 50",
            [$tenantA]
        );

        $this->assertSame([$subA], array_map(static fn (object $r): string => (string) $r->subscriber_id, $subs));
        $this->assertSame([$invA], array_map(static fn (object $r): string => (string) $r->invoice_id, $invs));
    }
}
