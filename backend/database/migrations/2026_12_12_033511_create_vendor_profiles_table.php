<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('vendor_key', 32)->unique(); // e.g., 'mikrotik', 'cisco_ios', 'juniper', 'huawei_vrp', 'zte', 'nokia_sros', 'accel_ppp', 'olt_tr069'
            $table->string('vendor_name', 64); // Human-readable name
            $table->string('os_family', 32); // e.g., 'RouterOS', 'IOS-XE', 'JunOS', 'VRP', 'ZXROS', 'SROS', 'Accel-PPP', 'TR-069'
            $table->string('auth_protocol', 32)->default('PAP'); // PAP, CHAP, MSCHAPv2, EAP-TTLS
            $table->boolean('acct_interim_support')->default(true);
            $table->integer('acct_interim_interval_default')->default(900); // seconds
            $table->boolean('coa_rfc5176_support')->default(true);
            $table->integer('coa_port')->default(3799);
            $table->string('rate_limit_vsa_format', 64); // 'mikrotik-rate-limit', 'cisco-avpair', 'huawei-rate', 'erx-policy', 'accel-rate', 'zte-rate', 'nokia-alc-rate'
            $table->json('rate_limit_vsa_mapping')->nullable(); // Detailed VSA attribute mapping
            $table->boolean('pppoe_support')->default(true);
            $table->boolean('ipoe_support')->default(false);
            $table->string('cgnat_log_format', 32)->nullable(); // 'rfc5176', 'huawei-cgnat', 'cisco-cgnat', 'nokia-alc-cgnat'
            $table->json('bng_capabilities')->nullable(); // ['ipoe', 'pppoe', 'l2tp', 'dhcpv4', 'dhcpv6', 'radius_proxy']
            $table->json('dictionary_files')->nullable(); // ['dictionary.mikrotik', 'dictionary.cisco', ...]
            $table->json('vsa_attributes')->nullable(); // Full VSA attribute definitions for reply/coa
            $table->string('code_status', 16)->default('IMPLEMENTED'); // IMPLEMENTED, PARTIAL, DESIGNED, BLOCKED
            $table->string('hardware_lab_status', 16)->default('NOT_VERIFIED'); // VERIFIED, PARTIAL, NOT_VERIFIED, MOCKED
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['vendor_key', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_profiles');
    }
};
