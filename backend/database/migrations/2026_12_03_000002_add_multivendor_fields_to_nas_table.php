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
        if (! Schema::hasTable('nas')) {
            return;
        }

        Schema::table('nas', function (Blueprint $table) {
            if (! Schema::hasColumn('nas', 'vendor')) {
                $table->string('vendor', 32)->default('mikrotik');
            }
            if (! Schema::hasColumn('nas', 'transport_protocol')) {
                $table->string('transport_protocol', 32)->default('api');
            }
            if (! Schema::hasColumn('nas', 'ssh_port')) {
                $table->integer('ssh_port')->default(22);
            }
            if (! Schema::hasColumn('nas', 'netconf_port')) {
                $table->integer('netconf_port')->default(830);
            }
            if (! Schema::hasColumn('nas', 'coa_port')) {
                $table->integer('coa_port')->default(3799);
            }
            if (! Schema::hasColumn('nas', 'capabilities')) {
                $table->json('capabilities')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('nas')) {
            return;
        }

        Schema::table('nas', function (Blueprint $table) {
            if (Schema::hasColumn('nas', 'capabilities')) {
                $table->dropColumn('capabilities');
            }
            if (Schema::hasColumn('nas', 'netconf_port')) {
                $table->dropColumn('netconf_port');
            }
            if (Schema::hasColumn('nas', 'ssh_port')) {
                $table->dropColumn('ssh_port');
            }
            if (Schema::hasColumn('nas', 'transport_protocol')) {
                $table->dropColumn('transport_protocol');
            }
            if (Schema::hasColumn('nas', 'vendor')) {
                $table->dropColumn('vendor');
            }
        });
    }
};
