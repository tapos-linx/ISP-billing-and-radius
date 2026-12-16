<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Zones table - Top level geographic division within a tenant
        if (! Schema::hasTable('zones')) {
            Schema::create('zones', function (Blueprint $table) {
                $table->id('zone_id');
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('code', 32)->comment('Short code for the zone, e.g., DHAKA_NORTH');
                $table->string('name', 128)->comment('Display name of the zone');
                $table->text('description')->nullable();
                $table->string('status', 32)->default('active')->index(); // active, inactive, maintenance
                $table->decimal('latitude', 10, 7)->nullable()->comment('Zone center latitude for mapping');
                $table->decimal('longitude', 10, 7)->nullable()->comment('Zone center longitude for mapping');
                $table->json('metadata')->nullable()->comment('Additional flexible data');
                $table->timestamps();

                // Composite unique for tenant + code
                $table->unique(['tenant_id', 'code']);
                $table->index(['tenant_id', 'status']);
            });
        }

        // 2. Subzones table - Second level geographic division within a zone
        if (! Schema::hasTable('subzones')) {
            Schema::create('subzones', function (Blueprint $table) {
                $table->id('subzone_id');
                $table->unsignedBigInteger('zone_id')->index();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('code', 32)->comment('Short code for the subzone, e.g., MIRPUR_10');
                $table->string('name', 128)->comment('Display name of the subzone');
                $table->text('description')->nullable();
                $table->string('status', 32)->default('active')->index(); // active, inactive, maintenance
                $table->decimal('latitude', 10, 7)->nullable();
                $table->decimal('longitude', 10, 7)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                // Composite unique for tenant + zone + code
                $table->unique(['tenant_id', 'zone_id', 'code']);
                $table->index(['tenant_id', 'zone_id', 'status']);
                $table->foreign('zone_id')->references('zone_id')->on('zones')->onDelete('cascade');
            });
        }

        // 3. Branches table - Third level geographic division within a subzone
        if (! Schema::hasTable('branches')) {
            Schema::create('branches', function (Blueprint $table) {
                $table->id('branch_id');
                $table->unsignedBigInteger('subzone_id')->index();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('code', 32)->comment('Short code for the branch, e.g., BR_MIRPUR_DHANMONDI');
                $table->string('name', 128)->comment('Display name of the branch');
                $table->text('address')->nullable()->comment('Physical address of the branch');
                $table->string('phone', 32)->nullable()->comment('Branch contact phone');
                $table->string('email', 128)->nullable()->comment('Branch contact email');
                $table->string('manager_name', 128)->nullable()->comment('Branch manager name');
                $table->string('status', 32)->default('active')->index(); // active, inactive, maintenance
                $table->decimal('latitude', 10, 7)->nullable();
                $table->decimal('longitude', 10, 7)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                // Composite unique for tenant + subzone + code
                $table->unique(['tenant_id', 'subzone_id', 'code']);
                $table->index(['tenant_id', 'subzone_id', 'status']);
                $table->foreign('subzone_id')->references('subzone_id')->on('subzones')->onDelete('cascade');
            });
        }

        // 4. Distribution Boxes table - Physical distribution points within a branch
        if (! Schema::hasTable('distribution_boxes')) {
            Schema::create('distribution_boxes', function (Blueprint $table) {
                $table->id('box_id');
                $table->unsignedBigInteger('branch_id')->index();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('code', 32)->comment('Short code for the box, e.g., DB_MIRPUR_DHAN_001');
                $table->string('name', 128)->comment('Display name/label of the distribution box');
                $table->text('address')->nullable()->comment('Physical installation address');
                $table->unsignedInteger('total_ports')->default(0)->comment('Total capacity of ports in this box');
                $table->unsignedInteger('used_ports')->default(0)->comment('Currently occupied ports');
                $table->unsignedInteger('reserved_ports')->default(0)->comment('Reserved/blocked ports');
                $table->string('box_type', 32)->default('fiber')->comment('fiber, copper, hybrid');
                $table->string('status', 32)->default('active')->index(); // active, inactive, maintenance, full
                $table->decimal('latitude', 10, 7)->nullable();
                $table->decimal('longitude', 10, 7)->nullable();
                $table->text('notes')->nullable()->comment('Installation notes, splice details, etc.');
                $table->json('metadata')->nullable();
                $table->timestamps();

                // Composite unique for tenant + branch + code
                $table->unique(['tenant_id', 'branch_id', 'code']);
                $table->index(['tenant_id', 'branch_id', 'status']);
                $table->foreign('branch_id')->references('branch_id')->on('branches')->onDelete('cascade');

                // Computed utilization percentage: used_ports / total_ports * 100
                // Available ports = total_ports - used_ports - reserved_ports
            });
        }

        // 5. Subscriber Move History table - Track subscriber location changes
        if (! Schema::hasTable('subscriber_move_history')) {
            Schema::create('subscriber_move_history', function (Blueprint $table) {
                $table->id('move_id');
                $table->uuid('subscriber_id')->index();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->unsignedBigInteger('from_zone_id')->nullable()->index();
                $table->unsignedBigInteger('from_subzone_id')->nullable()->index();
                $table->unsignedBigInteger('from_branch_id')->nullable()->index();
                $table->unsignedBigInteger('from_box_id')->nullable()->index();
                $table->unsignedBigInteger('to_zone_id')->nullable()->index();
                $table->unsignedBigInteger('to_subzone_id')->nullable()->index();
                $table->unsignedBigInteger('to_branch_id')->nullable()->index();
                $table->unsignedBigInteger('to_box_id')->nullable()->index();
                $table->string('reason', 64)->comment('Reason for move: relocation, upgrade, maintenance, service_change, technician_request');
                $table->text('notes')->nullable()->comment('Additional details about the move');
                $table->unsignedInteger('requested_by_user_id')->nullable()->index()->comment('User who requested the move');
                $table->unsignedInteger('approved_by_user_id')->nullable()->index()->comment('User who approved the move');
                $table->string('status', 32)->default('pending')->index(); // pending, approved, completed, cancelled, rolled_back
                $table->timestamp('scheduled_at')->nullable()->index()->comment('When the move is scheduled');
                $table->timestamp('completed_at')->nullable()->index()->comment('When the move was completed');
                $table->timestamps();

                $table->index(['tenant_id', 'subscriber_id']);
                $table->index(['tenant_id', 'status']);
                $table->index(['subscriber_id', 'completed_at']);
            });
        }

        // 6. Add geographic hierarchy foreign keys to subscribers table
        // (run only if subscribers table exists and columns don't exist)
        if (Schema::hasTable('subscribers')) {
            Schema::table('subscribers', function (Blueprint $table) {
                if (! Schema::hasColumn('subscribers', 'zone_id')) {
                    $table->unsignedBigInteger('zone_id')->nullable()->index()->after('tenant_id');
                }
                if (! Schema::hasColumn('subscribers', 'subzone_id')) {
                    $table->unsignedBigInteger('subzone_id')->nullable()->index()->after('zone_id');
                }
                if (! Schema::hasColumn('subscribers', 'branch_id')) {
                    $table->unsignedBigInteger('branch_id')->nullable()->index()->after('subzone_id');
                }
                if (! Schema::hasColumn('subscribers', 'box_id')) {
                    $table->unsignedBigInteger('box_id')->nullable()->index()->after('branch_id');
                }
                if (! Schema::hasColumn('subscribers', 'port_number')) {
                    $table->unsignedInteger('port_number')->nullable()->comment('Port number within the distribution box')->after('box_id');
                }
            });

            // Add foreign key constraints (skip for Citus distributed tables)
            $isCitus = collect(DB::select("SELECT extname FROM pg_extension WHERE extname = 'citus'"))
                ->isNotEmpty();

            if (! $isCitus) {
                Schema::table('subscribers', function (Blueprint $table) {
                    // Only add FK if columns exist and FKs don't already exist
                    try {
                        $table->foreign('zone_id')->references('zone_id')->on('zones')->onDelete('set null');
                    } catch (Throwable) {
                    }
                    try {
                        $table->foreign('subzone_id')->references('subzone_id')->on('subzones')->onDelete('set null');
                    } catch (Throwable) {
                    }
                    try {
                        $table->foreign('branch_id')->references('branch_id')->on('branches')->onDelete('set null');
                    } catch (Throwable) {
                    }
                    try {
                        $table->foreign('box_id')->references('box_id')->on('distribution_boxes')->onDelete('set null');
                    } catch (Throwable) {
                    }
                });
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Remove foreign keys and columns from subscribers
        if (Schema::hasTable('subscribers')) {
            Schema::table('subscribers', function (Blueprint $table) {
                $table->dropForeign(['zone_id']);
                $table->dropForeign(['subzone_id']);
                $table->dropForeign(['branch_id']);
                $table->dropForeign(['box_id']);
                $table->dropColumn(['zone_id', 'subzone_id', 'branch_id', 'box_id', 'port_number']);
            });
        }

        Schema::dropIfExists('subscriber_move_history');
        Schema::dropIfExists('distribution_boxes');
        Schema::dropIfExists('branches');
        Schema::dropIfExists('subzones');
        Schema::dropIfExists('zones');
    }
};
