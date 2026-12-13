<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Subscribers table - Citus 128-shard distributed table (matching infra schema)
        if (! Schema::hasTable('subscribers')) {
            Schema::create('subscribers', function (Blueprint $table) {
                $table->string('subscriber_id')->primary();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->unsignedInteger('tariff_id')->nullable()->index();
                $table->string('username', 64);
                $table->unique(['subscriber_id', 'username']);
                $table->string('mac_address', 17)->nullable()->index();
                $table->unsignedInteger('vlan_id')->nullable();
                $table->string('bandwidth_profile', 64)->nullable();
                $table->string('status', 32)->default('active')->index(); // active | expired | suspended | vacation
                $table->timestamp('expires_at')->nullable()->index();
                $table->timestamp('grace_until')->nullable()->index();
                $table->timestamp('vacation_until')->nullable()->index();
                $table->boolean('auto_pay_enabled')->default(false);
                $table->decimal('pro_rata_balance', 10, 2)->default(0.00);
                $table->timestamp('phone_verified_at')->nullable();
                $table->string('portal_otp_hash', 255)->nullable();
                $table->timestamp('portal_otp_expires_at')->nullable();
                $table->timestamp('last_portal_login_at')->nullable();
                $table->timestamp('suspended_at')->nullable();
                $table->string('dunning_state', 32)->default('active')->index();
                $table->timestamps();

                // Composite indices for Citus co-location queries
                $table->index(['tenant_id', 'status']);
                $table->index(['tenant_id', 'expires_at']);
                $table->index(['tenant_id', 'grace_until']);
            });
        }

        // 2. Tariffs table (reference table - replicated to all Citus workers)
        if (! Schema::hasTable('tariffs')) {
            Schema::create('tariffs', function (Blueprint $table) {
                $table->id('tariff_id');
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('name', 64);
                $table->string('rate_limit', 64)->comment('e.g. 20M/20M');
                $table->decimal('price_bdt', 10, 2);
                $table->unsignedInteger('validity_days')->default(30);
                $table->timestamps();
            });
        }

        // 3. NAS table (reference table - replicated to all Citus workers)
        if (! Schema::hasTable('nas')) {
            Schema::create('nas', function (Blueprint $table) {
                $table->id();
                $table->string('nasname', 128)->unique();
                $table->string('shortname', 32)->nullable();
                $table->string('type', 30)->default('mikrotik');
                $table->unsignedInteger('ports')->default(1812);
                $table->string('secret', 128);
                $table->string('server', 64)->nullable();
                $table->unsignedInteger('coa_port')->default(3799);
                $table->text('description')->nullable();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('api_host', 128)->nullable();
                $table->unsignedInteger('api_port')->default(8728);
                $table->string('api_username', 64)->nullable();
                $table->text('api_password_encrypted')->nullable();
                $table->boolean('api_use_tls')->default(true);
                $table->timestamp('last_synced_at')->nullable();
                $table->string('sync_status', 32)->default('pending');
                $table->timestamps();
            });
        }

        // 4. radcheck table - distributed, co-located with subscribers
        if (! Schema::hasTable('radcheck')) {
            Schema::create('radcheck', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->uuid('subscriber_id')->index();
                $table->string('username', 64)->index();
                $table->string('attribute', 64)->default('Cleartext-Password');
                $table->char('op', 2)->default(':=');
                $table->string('value', 253);
                $table->timestamps();

                $table->index(['subscriber_id', 'username']);
            });
        }

        // 5. radreply table - distributed, co-located with subscribers
        if (! Schema::hasTable('radreply')) {
            Schema::create('radreply', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->uuid('subscriber_id')->index();
                $table->string('username', 64)->index();
                $table->string('attribute', 64);
                $table->char('op', 2)->default(':=');
                $table->string('value', 253);
                $table->timestamps();

                $table->index(['subscriber_id', 'username']);
            });
        }

        // 6. radgroupcheck table (reference table)
        if (! Schema::hasTable('radgroupcheck')) {
            Schema::create('radgroupcheck', function (Blueprint $table) {
                $table->id();
                $table->string('groupname', 64)->index();
                $table->string('attribute', 64);
                $table->char('op', 2)->default(':=');
                $table->string('value', 253);
            });
        }

        // 7. radgroupreply table (reference table)
        if (! Schema::hasTable('radgroupreply')) {
            Schema::create('radgroupreply', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('groupname', 64)->index();
                $table->string('attribute', 64);
                $table->char('op', 2)->default(':=');
                $table->string('value', 253);
                $table->unsignedInteger('prio')->default(0);
            });
        }

        // 8. radusergroup table (reference table)
        if (! Schema::hasTable('radusergroup')) {
            Schema::create('radusergroup', function (Blueprint $table) {
                $table->id();
                $table->string('username', 64)->index();
                $table->string('groupname', 64)->index();
                $table->unsignedInteger('priority')->default(1);
            });
        }

        // 9. radpostauth table (reference table)
        if (! Schema::hasTable('radpostauth')) {
            Schema::create('radpostauth', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('username', 64)->index();
                $table->string('pass', 64);
                $table->string('reply', 32);
                $table->timestamp('authdate')->useCurrent()->index();
                $table->string('nasipaddress', 45)->nullable();
                $table->string('class', 64)->nullable();
            });
        }

        // 10. radacct table - distributed by subscriber_id (128 shards), co-located with subscribers
        if (! Schema::hasTable('radacct')) {
            Schema::create('radacct', function (Blueprint $table) {
                $table->bigIncrements('radacctid');
                $table->uuid('subscriber_id')->index();
                $table->string('acctsessionid', 64)->index();
                $table->string('acctuniqueid', 32)->index();
                $table->string('username', 64)->index();
                $table->string('realm', 64)->nullable();
                $table->ipAddress('nasipaddress')->index();
                $table->string('nasportid', 32)->nullable();
                $table->string('nasporttype', 32)->nullable();
                $table->timestamp('acctstarttime')->useCurrent()->index();
                $table->timestamp('acctupdatetime')->nullable();
                $table->timestamp('acctstoptime')->nullable();
                $table->unsignedInteger('acctinterval')->nullable();
                $table->bigInteger('acctsessiontime')->nullable();
                $table->string('acctauthentic', 32)->nullable();
                $table->string('connectinfo_start', 128)->nullable();
                $table->string('connectinfo_stop', 128)->nullable();
                $table->bigInteger('acctinputoctets')->default(0);
                $table->bigInteger('acctoutputoctets')->default(0);
                $table->string('calledstationid', 50)->nullable();
                $table->string('callingstationid', 50)->nullable();
                $table->string('acctterminatecause', 32)->nullable();
                $table->string('servicetype', 32)->nullable();
                $table->string('framedprotocol', 32)->nullable();
                $table->ipAddress('framedipaddress')->nullable()->index();
                $table->ipAddress('framedipv6prefix')->nullable();
                $table->unsignedInteger('tenant_id')->default(1)->index();

                // Composite indices for high-performance queries
                $table->index(['username', 'acctstarttime']);
                $table->index(['tenant_id', 'acctstarttime']);
                $table->index(['subscriber_id', 'acctstarttime']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('radacct');
        Schema::dropIfExists('radpostauth');
        Schema::dropIfExists('radusergroup');
        Schema::dropIfExists('radgroupreply');
        Schema::dropIfExists('radgroupcheck');
        Schema::dropIfExists('radreply');
        Schema::dropIfExists('radcheck');
        Schema::dropIfExists('nas');
        Schema::dropIfExists('tariffs');
        Schema::dropIfExists('subscribers');
    }
};
