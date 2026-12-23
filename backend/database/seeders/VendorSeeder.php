<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Tenant;
use App\Models\Vendor;
use Illuminate\Database\Seeder;

class VendorSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::firstOrCreate(
            ['slug' => 'sbnetworks'],
            ['name' => 'SB Networks', 'type' => 'enterprise', 'status' => 'active']
        );

        $vendors = [
            [
                'vendor_code' => 'OFFICE-SUPPLY',
                'vendor_name' => 'Office Supply Co.',
                'contact_person' => 'John Doe',
                'email' => 'john@officesupply.com',
                'phone' => '+8801700123456',
                'address' => '123 Main St, Dhaka',
                'tax_id' => 'TIN-123456',
                'currency' => 'BDT',
            ],
            [
                'vendor_code' => 'NETWORK-GEAR',
                'vendor_name' => 'Network Gear Imports',
                'contact_person' => 'Jane Smith',
                'email' => 'jane@networkgear.com',
                'phone' => '+8801800123456',
                'address' => '45 Industrial Ave, Chattogram',
                'tax_id' => 'TIN-789012',
                'currency' => 'USD',
            ],
            [
                'vendor_code' => 'FIBER-CABLE',
                'vendor_name' => 'Fiber Cable Ltd.',
                'contact_person' => 'Robert Karim',
                'email' => 'robert@fibercable.com',
                'phone' => '+8801900123456',
                'address' => '78 Fiber Road, Gazipur',
                'tax_id' => 'TIN-345678',
                'currency' => 'BDT',
            ],
        ];

        foreach ($vendors as $vendor) {
            Vendor::firstOrCreate(
                ['vendor_code' => $vendor['vendor_code'], 'tenant_id' => $tenant->id],
                array_merge($vendor, [
                    'is_active' => true,
                    'tenant_id' => $tenant->id,
                ])
            );
        }
    }
}
