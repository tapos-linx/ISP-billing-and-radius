<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ResellerWallet;
use App\Services\Reseller\ResellerWalletService;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use InvalidArgumentException;
use Tests\TestCase;

class ResellerHierarchyFeatureTest extends TestCase
{
    use DatabaseTransactions;

    public function test_3_tier_hierarchy_via_parent_and_children(): void
    {
        $master = ResellerWallet::factory()->create([
            'tenant_id' => 1,
            'reseller_id' => 101,
            'commission_rate_pct' => 10.0,
            'hierarchy_depth' => 0,
        ]);

        $sub = ResellerWallet::factory()->create([
            'tenant_id' => 1,
            'reseller_id' => 102,
            'commission_rate_pct' => 15.0,
            'parent_wallet_id' => $master->wallet_id,
            'hierarchy_depth' => 1,
        ]);

        $agent = ResellerWallet::factory()->create([
            'tenant_id' => 1,
            'reseller_id' => 103,
            'commission_rate_pct' => 20.0,
            'parent_wallet_id' => $sub->wallet_id,
            'hierarchy_depth' => 2,
        ]);

        /** @var ResellerWallet|null $masterChild */
        $masterChild = $master->children()->first();
        $this->assertInstanceOf(ResellerWallet::class, $masterChild);
        $this->assertSame($sub->wallet_id, $masterChild->wallet_id);

        /** @var ResellerWallet|null $subChild */
        $subChild = $sub->children()->first();
        $this->assertInstanceOf(ResellerWallet::class, $subChild);
        $this->assertSame($agent->wallet_id, $subChild->wallet_id);

        /** @var ResellerWallet|null $agentParent */
        $agentParent = $agent->parent()->first();
        $this->assertInstanceOf(ResellerWallet::class, $agentParent);
        $this->assertSame($sub->wallet_id, $agentParent->wallet_id);

        /** @var ResellerWallet|null $subParent */
        $subParent = $sub->parent()->first();
        $this->assertInstanceOf(ResellerWallet::class, $subParent);
        $this->assertSame($master->wallet_id, $subParent->wallet_id);

        $this->assertNull($master->parent()->first());
    }

    public function test_ancestors_stops_safely_on_cycle(): void
    {
        $walletA = ResellerWallet::factory()->create([
            'tenant_id' => 1,
            'reseller_id' => 201,
        ]);

        $walletB = ResellerWallet::factory()->create([
            'tenant_id' => 1,
            'reseller_id' => 202,
            'parent_wallet_id' => $walletA->wallet_id,
        ]);

        $walletA->update(['parent_wallet_id' => $walletB->wallet_id]);

        $ancestors = $walletB->ancestors(5);
        $this->assertCount(1, $ancestors);
        $this->assertSame($walletA->wallet_id, $ancestors[0]->wallet_id);
    }

    public function test_calculate_commission_cascade_with_override_and_fallback(): void
    {
        $master = ResellerWallet::factory()->create([
            'tenant_id' => 1,
            'reseller_id' => 301,
            'commission_rate_pct' => 10.0,
            'override_commission_pct' => 5.0,
            'hierarchy_depth' => 0,
        ]);

        $sub = ResellerWallet::factory()->create([
            'tenant_id' => 1,
            'reseller_id' => 302,
            'commission_rate_pct' => 15.0,
            'override_commission_pct' => null,
            'parent_wallet_id' => $master->wallet_id,
            'hierarchy_depth' => 1,
        ]);

        $agent = ResellerWallet::factory()->create([
            'tenant_id' => 1,
            'reseller_id' => 303,
            'commission_rate_pct' => 20.0,
            'override_commission_pct' => null,
            'parent_wallet_id' => $sub->wallet_id,
            'hierarchy_depth' => 2,
        ]);

        $service = app(ResellerWalletService::class);
        $cascade = $service->calculateCommissionCascade($agent, 1000.0);

        $this->assertCount(3, $cascade);

        $this->assertSame($agent->wallet_id, $cascade[0]['wallet_id']);
        $this->assertSame(0, $cascade[0]['depth']);
        $this->assertEquals(20.0, $cascade[0]['rate_pct']);
        $this->assertEquals(200.0, $cascade[0]['commission_bdt']);

        $this->assertSame($sub->wallet_id, $cascade[1]['wallet_id']);
        $this->assertSame(1, $cascade[1]['depth']);
        $this->assertEquals(15.0, $cascade[1]['rate_pct']);
        $this->assertEquals(150.0, $cascade[1]['commission_bdt']);

        $this->assertSame($master->wallet_id, $cascade[2]['wallet_id']);
        $this->assertSame(2, $cascade[2]['depth']);
        $this->assertEquals(5.0, $cascade[2]['rate_pct']);
        $this->assertEquals(50.0, $cascade[2]['commission_bdt']);
    }

    public function test_calculate_commission_cascade_throws_on_negative_amount(): void
    {
        $wallet = ResellerWallet::factory()->create([
            'tenant_id' => 1,
            'reseller_id' => 401,
            'commission_rate_pct' => 15.0,
        ]);

        $service = app(ResellerWalletService::class);

        $this->expectException(InvalidArgumentException::class);
        $service->calculateCommissionCascade($wallet, -100.0);
    }

    public function test_tenant_isolation_scopes_wallets(): void
    {
        $tenant1Wallet = ResellerWallet::factory()->create([
            'tenant_id' => 1,
            'reseller_id' => 501,
        ]);

        $tenant2Wallet = ResellerWallet::factory()->create([
            'tenant_id' => 2,
            'reseller_id' => 502,
        ]);

        PostgresTenantGuc::set(1);
        $t1 = ResellerWallet::query()->where('tenant_id', 1)->pluck('wallet_id')->all();
        PostgresTenantGuc::set(2);
        $t2 = ResellerWallet::query()->where('tenant_id', 2)->pluck('wallet_id')->all();
        PostgresTenantGuc::clear();

        $this->assertContains($tenant1Wallet->wallet_id, $t1);
        $this->assertNotContains($tenant2Wallet->wallet_id, $t1);
        $this->assertContains($tenant2Wallet->wallet_id, $t2);
        $this->assertNotContains($tenant1Wallet->wallet_id, $t2);
    }
}
