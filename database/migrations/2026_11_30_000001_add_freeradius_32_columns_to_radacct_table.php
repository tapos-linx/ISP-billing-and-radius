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
        if (! Schema::hasTable('radacct')) {
            return;
        }

        Schema::table('radacct', function (Blueprint $table): void {
            if (! Schema::hasColumn('radacct', 'acctterminatecause')) {
                $table->string('acctterminatecause', 32)->nullable();
            }
            if (! Schema::hasColumn('radacct', 'framedipv6address')) {
                $table->string('framedipv6address', 45)->nullable();
            }
            if (! Schema::hasColumn('radacct', 'framedinterfaceid')) {
                $table->string('framedinterfaceid', 44)->nullable();
            }
            if (! Schema::hasColumn('radacct', 'delegatedipv6prefix')) {
                $table->string('delegatedipv6prefix', 45)->nullable();
            }
            if (! Schema::hasColumn('radacct', 'class')) {
                $table->string('class', 64)->nullable();
            }
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE radacct ALTER COLUMN acctsessionid SET DEFAULT ''");
            DB::statement("ALTER TABLE radacct ALTER COLUMN acctuniqueid SET DEFAULT ''");
            DB::statement("ALTER TABLE radacct ALTER COLUMN username SET DEFAULT ''");
            DB::statement("ALTER TABLE radacct ALTER COLUMN nasipaddress SET DEFAULT '0.0.0.0'::inet");
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('radacct')) {
            return;
        }

        Schema::table('radacct', function (Blueprint $table): void {
            $cols = array_filter(
                ['acctterminatecause', 'framedipv6address', 'framedinterfaceid', 'delegatedipv6prefix', 'class'],
                fn (string $col): bool => Schema::hasColumn('radacct', $col)
            );
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};