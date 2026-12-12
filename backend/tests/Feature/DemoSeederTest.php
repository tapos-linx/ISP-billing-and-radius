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
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    /** @test */
    public function demo_seeder_is_idempotent_running_twice_yields_identical_counts(): void
    {
        // Run the seeder the first time
        $this->artisan('db:seed', ['--seeder' => 'DemoSeeder']);

        // Count all seeded entities
        $tenantCount = Tenant::count();
        $packageCount = Package::count();
        $nasCount = Nas::count();
        $subscriberCount = Subscriber::count();
        $invoiceCount = Invoice::count();
        $paymentCount = Payment::count();
        $userCount = User::where('email', 'admin.demo@sbnetworks.bd')->count();

        // Run the seeder a second time (idempotency check)
        $this->artisan('db:seed', ['--seeder' => 'DemoSeeder']);

        // Assert counts are unchanged after re-running
        $this->assertSame($tenantCount, Tenant::count(), 'Tenant count should be identical after second seeder run.');
        $this->assertSame($packageCount, Package::count(), 'Package count should be identical after second seeder run.');
        $this->assertSame($nasCount, Nas::count(), 'NAS count should be identical after second seeder run.');
        $this->assertSame($subscriberCount, Subscriber::count(), 'Subscriber count should be identical after second seeder run.');
        $this->assertSame($invoiceCount, Invoice::count(), 'Invoice count should be identical after second seeder run.');
        $this->assertSame($paymentCount, Payment::count(), 'Payment count should be identical after second seeder run.');
        $this->assertSame($userCount, User::where('email', 'admin.demo@sbnetworks.bd')->count(), 'Demo admin user count should be identical after second seeder run.');
    }

    /** @test */
    public function demo_seeder_populates_all_required_entities(): void
    {
        $this->artisan('db:seed', ['--seeder' => 'DemoSeeder']);

        // 2 Tenants
        $this->assertEquals(2, Tenant::count());

        // 3 Packages
        $this->assertEquals(3, Package::count());

        // 2 Mock NAS devices
        $this->assertEquals(2, Nas::count());

        // 10 Subscribers
        $this->assertEquals(10, Subscriber::count());

        // 10 Invoices (one per subscriber)
        $this->assertEquals(10, Invoice::count());

        // 10 Payments (one per invoice)
        $this->assertEquals(10, Payment::count());

        // 1 Demo admin user
        $this->assertEquals(1, User::where('email', 'admin.demo@sbnetworks.bd')->count());
    }

    /** @test */
    public function demo_seeder_has_distinct_tenants(): void
    {
        $this->artisan('db:seed', ['--seeder' => 'DemoSeeder']);

        $tenants = Tenant::all();

        $this->assertCount(2, $tenants);
        $this->assertTrue($tenants->pluck('slug')->contains('sbnetworks'));
        $this->assertTrue($tenants->pluck('slug')->contains('demoisp'));
        $this->assertNotEquals($tenants->first('slug'), $tenants->last('slug'));
    }

    /** @test */
    public function demo_seeder_has_packages_with_vat_metadata(): void
    {
        $this->artisan('db:seed', ['--seeder' => 'DemoSeeder']);

        $packages = Package::all();

        $this->assertCount(3, $packages);

        /** @var Package $pkg */
        foreach ($packages as $pkg) {
            // Each package should have NBR 5% VAT metadata
            $this->assertEquals(5.00, $pkg->vat_rate_percent, 'Package should have NBR 5% VAT metadata.');
            $this->assertStringContainsString('VAT', $pkg->description, 'Package description should include VAT metadata.');
        }
    }

    /** @test */
    public function demo_seeder_has_mock_nas_with_rfc5737_ips(): void
    {
        $this->artisan('db:seed', ['--seeder' => 'DemoSeeder']);

        $nas = Nas::all();

        $this->assertCount(2, $nas);

        /** @var Nas $n */
        foreach ($nas as $n) {
            // RFC 5737 documentation range: 203.0.113.0/24
            $this->assertStringStartsWith('203.0.113.', $n->server, 'NAS server should use RFC 5737 documentation IP range.');
            $this->assertStringContainsString('mikrotik', $n->vendor, 'NAS vendor should be MikroTik (MIKROTIK_MOCK compatible).');
        }
    }

    /** @test */
    public function demo_seeder_has_subscribers_with_packages_and_status(): void
    {
        $this->artisan('db:seed', ['--seeder' => 'DemoSeeder']);

        $subscribers = Subscriber::all();

        $this->assertCount(10, $subscribers);

        // All subscribers should be active
        $this->assertTrue($subscribers->every(fn ($s) => $s->status === 'active'));

        // Each subscriber should have a tariff/package assigned
        $this->assertTrue($subscribers->every(fn ($s) => $s->tariff_id !== null));
    }

    /** @test */
    public function demo_seeder_has_demo_admin_user_marked_non_production(): void
    {
        $this->artisan('db:seed', ['--seeder' => 'DemoSeeder']);

        $user = User::where('email', 'admin.demo@sbnetworks.bd')->first();

        $this->assertNotNull($user);
        $this->assertEquals('Demo Admin User', $user->name);
        // Email domain clearly indicates non-production/demo use
        $this->assertStringContainsString('demo', $user->email);
    }
}
