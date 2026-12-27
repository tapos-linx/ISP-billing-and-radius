<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Nas;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    protected function tearDown(): void
    {
        PostgresTenantGuc::clear();
        parent::tearDown();
    }

    /**
     * The two tenant slugs the DemoSeeder owns.
     *
     * @var list<string>
     */
    private const DEMO_TENANT_SLUGS = ['sbnetworks', 'demoisp'];

    /**
     * The two mock NAS devices the DemoSeeder owns.
     *
     * @var list<string>
     */
    private const DEMO_NAS_NAMES = ['203.0.113.10', '203.0.113.11'];

    /**
     * Subscriber usernames the DemoSeeder owns: <label>-sb / <label>-dp.
     *
     * @var list<string>
     */
    private const DEMO_SUBSCRIBER_SUFFIXES = ['-sb', '-dp'];

    #[Test]
    public function demo_seeder_is_idempotent_running_twice_yields_identical_counts(): void
    {
        // Run the seeder the first time
        $this->artisan('db:seed', ['--class' => 'DemoSeeder']);

        // Count all seeded entities across both demo tenants
        PostgresTenantGuc::setSuperAdmin(true);
        $tenantCount = Tenant::count();
        $packageCount = Package::count();
        $nasCount = Nas::count();
        $subscriberCount = Subscriber::count();
        $invoiceCount = Invoice::count();
        $paymentCount = Payment::count();
        $userCount = User::where('email', 'admin.demo@sbnetworks.bd')->count();

        // Run the seeder a second time (idempotency check)
        $this->artisan('db:seed', ['--class' => 'DemoSeeder']);

        // Assert counts are unchanged after re-running
        PostgresTenantGuc::setSuperAdmin(true);
        $this->assertSame($tenantCount, Tenant::count(), 'Tenant count should be identical after second seeder run.');
        $this->assertSame($packageCount, Package::count(), 'Package count should be identical after second seeder run.');
        $this->assertSame($nasCount, Nas::count(), 'NAS count should be identical after second seeder run.');
        $this->assertSame($subscriberCount, Subscriber::count(), 'Subscriber count should be identical after second seeder run.');
        $this->assertSame($invoiceCount, Invoice::count(), 'Invoice count should be identical after second seeder run.');
        $this->assertSame($paymentCount, Payment::count(), 'Payment count should be identical after second seeder run.');
        $this->assertSame($userCount, User::where('email', 'admin.demo@sbnetworks.bd')->count(), 'Demo admin user count should be identical after second seeder run.');
    }

    #[Test]
    public function demo_seeder_populates_all_required_entities(): void
    {
        $this->artisan('db:seed', ['--class' => 'DemoSeeder']);
        app(TenantContext::class)->setSuperAdmin(true);

        // 2 Tenants. Scoped to the seeder's own slugs: the shared test database
        // also carries the carrier-hq tenant provisioned by a migration, which
        // the seeder neither owns nor deletes.
        $this->assertEquals(2, $this->demoTenants()->count());

        // 3 Packages
        $this->assertEquals(3, Package::count());

        // 2 Mock NAS devices
        $this->assertEquals(2, $this->demoNasDevices()->count());

        // 10 Subscribers
        $this->assertEquals(10, $this->demoSubscribers()->count());

        // 10 Invoices (one per subscriber)
        $this->assertEquals(10, $this->demoInvoices()->count());

        // 10 Payments (one per invoice)
        $this->assertEquals(10, $this->demoPayments()->count());

        // 1 Demo admin user
        $this->assertEquals(1, User::where('email', 'admin.demo@sbnetworks.bd')->count());
    }

    #[Test]
    public function demo_seeder_has_distinct_tenants(): void
    {
        $this->artisan('db:seed', ['--class' => 'DemoSeeder']);
        PostgresTenantGuc::setSuperAdmin(true);

        $tenants = $this->demoTenants();

        $this->assertCount(2, $tenants);
        $this->assertTrue($tenants->pluck('slug')->contains('sbnetworks'));
        $this->assertTrue($tenants->pluck('slug')->contains('demoisp'));
        $this->assertNotEquals($tenants->first()?->slug, $tenants->last()?->slug);
    }

    #[Test]
    public function demo_seeder_has_packages_with_vat_metadata(): void
    {
        $this->artisan('db:seed', ['--class' => 'DemoSeeder']);
        app(TenantContext::class)->setSuperAdmin(true);

        $packages = Package::all();

        $this->assertCount(3, $packages);

        /** @var Package $pkg */
        foreach ($packages as $pkg) {
            // Each package should have NBR 5% VAT metadata
            $this->assertEquals(5.00, $pkg->vat_rate_percent, 'Package should have NBR 5% VAT metadata.');
            $this->assertNotNull($pkg->description, 'Package description should not be null.');
            $this->assertStringContainsString('VAT', (string) $pkg->description, 'Package description should include VAT metadata.');
        }
    }

    #[Test]
    public function demo_seeder_has_mock_nas_with_rfc5737_ips(): void
    {
        $this->artisan('db:seed', ['--class' => 'DemoSeeder']);
        PostgresTenantGuc::setSuperAdmin(true);

        $nas = $this->demoNasDevices();

        $this->assertCount(2, $nas);

        /** @var Nas $n */
        foreach ($nas as $n) {
            // RFC 5737 documentation range: 203.0.113.0/24
            $this->assertStringStartsWith('203.0.113.', (string) $n->nasname, 'NAS nasname should use RFC 5737 documentation IP range.');
            $this->assertStringContainsString('mikrotik', $n->vendor, 'NAS vendor should be MikroTik (MIKROTIK_MOCK compatible).');
        }
    }

    #[Test]
    public function demo_seeder_has_subscribers_with_packages_and_status(): void
    {
        $this->artisan('db:seed', ['--class' => 'DemoSeeder']);
        PostgresTenantGuc::setSuperAdmin(true);

        $subscribers = $this->demoSubscribers();

        $this->assertCount(10, $subscribers);

        // All subscribers should be active
        $this->assertTrue($subscribers->every(fn ($s) => $s->status === 'active'));

        // Each subscriber should have a tariff/package assigned
        $this->assertTrue($subscribers->every(fn ($s) => $s->tariff_id !== null));
    }

    #[Test]
    public function demo_seeder_has_demo_admin_user_marked_non_production(): void
    {
        $this->artisan('db:seed', ['--class' => 'DemoSeeder']);
        PostgresTenantGuc::setSuperAdmin(true);

        $user = User::where('email', 'admin.demo@sbnetworks.bd')->first();

        $this->assertNotNull($user);
        $this->assertEquals('Demo Admin User', $user->name);
        // Email domain clearly indicates non-production/demo use
        $this->assertStringContainsString('demo', $user->email);
    }

    // -------------------------------------------------------------------------
    // Seeder-owned row scopes
    //
    // The shared test database also carries tenants provisioned by migrations
    // and rows committed by other suites, so every count below is scoped to
    // the identities the DemoSeeder itself creates. The seeder never deletes
    // foreign rows, and making it do so would be a destructive change.
    // -------------------------------------------------------------------------

    /**
     * @return Collection<int, Tenant>
     */
    private function demoTenants(): Collection
    {
        return Tenant::withoutGlobalScopes()->whereIn('slug', self::DEMO_TENANT_SLUGS)->get();
    }

    /**
     * @return Collection<int, Nas>
     */
    private function demoNasDevices(): Collection
    {
        return Nas::withoutGlobalScopes()->whereIn('nasname', self::DEMO_NAS_NAMES)->get();
    }

    /**
     * @return Collection<int, Subscriber>
     */
    private function demoSubscribers(): Collection
    {
        $query = Subscriber::withoutGlobalScopes();

        return $query->where(function ($builder): void {
            foreach (self::DEMO_SUBSCRIBER_SUFFIXES as $suffix) {
                $builder->orWhere('username', 'like', '%'.$suffix);
            }
        })->get();
    }

    /**
     * @return Collection<int, Invoice>
     */
    private function demoInvoices(): Collection
    {
        return Invoice::withoutGlobalScopes()
            ->whereIn('subscriber_id', $this->demoSubscribers()->pluck('subscriber_id'))
            ->get();
    }

    /**
     * @return Collection<int, Payment>
     */
    private function demoPayments(): Collection
    {
        return Payment::withoutGlobalScopes()
            ->whereIn('invoice_id', $this->demoInvoices()->pluck('invoice_id'))
            ->get();
    }
}
