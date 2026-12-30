<?php

declare(strict_types=1);

namespace Tests\Feature\Citus;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PaymentsPrimaryKeyMigrationTest extends TestCase
{
    public function test_payments_pk_migration_contains_no_volatile_sql_update_functions(): void
    {
        $path = database_path('migrations/2026_12_08_205843_fix_payments_table_primary_key.php');
        $source = file_get_contents($path);
        $this->assertIsString($source);

        $this->assertDoesNotMatchRegularExpression('/\bgen_random_uuid\s*\(/i', $source);
        $this->assertDoesNotMatchRegularExpression('/\buuid_generate_v\d+\s*\(/i', $source);
        $this->assertStringContainsString('Str::uuid()', $source);
        $this->assertStringContainsString('ALTER TABLE payments ALTER COLUMN payment_id SET NOT NULL', $source);
        $this->assertStringContainsString('ALTER TABLE payments ALTER COLUMN payment_id DROP NOT NULL', $source);
        $this->assertStringContainsString("['tenant_id', 'payment_id']", $source);
    }

    public function test_payments_table_has_composite_primary_key_and_not_null_payment_id(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires PostgreSQL / Citus catalog.');
        }

        $nullable = DB::selectOne(
            "SELECT is_nullable
             FROM information_schema.columns
             WHERE table_schema = 'public'
               AND table_name = 'payments'
               AND column_name = 'payment_id'"
        );
        $this->assertNotNull($nullable);
        $this->assertSame('NO', $nullable->is_nullable);

        $pkColumns = collect(DB::select(
            "SELECT kcu.column_name
             FROM information_schema.table_constraints tc
             JOIN information_schema.key_column_usage kcu
               ON tc.constraint_name = kcu.constraint_name
              AND tc.table_schema = kcu.table_schema
             WHERE tc.table_schema = 'public'
               AND tc.table_name = 'payments'
               AND tc.constraint_type = 'PRIMARY KEY'
             ORDER BY kcu.ordinal_position"
        ))->pluck('column_name')->all();

        $this->assertSame(['tenant_id', 'payment_id'], $pkColumns);
    }
}
