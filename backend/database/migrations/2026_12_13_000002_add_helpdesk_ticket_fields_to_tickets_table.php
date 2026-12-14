<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * P0-13: align the tickets table with the columns App\Models\Ticket,
     * TicketResource, and the helpdesk screens already declare.
     *
     * Additive and reversible; existing rows keep working because every added
     * column is nullable.
     */
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            if (! Schema::hasColumn('tickets', 'ticket_number')) {
                $table->string('ticket_number', 64)->nullable()->index();
            }

            if (! Schema::hasColumn('tickets', 'assigned_to_user_id')) {
                $table->unsignedInteger('assigned_to_user_id')->nullable()->index();
            }

            if (! Schema::hasColumn('tickets', 'sla_due_at')) {
                $table->timestamp('sla_due_at')->nullable();
            }

            if (! Schema::hasColumn('tickets', 'resolved_at')) {
                $table->timestamp('resolved_at')->nullable();
            }
        });
    }

    /**
     * Reverse the migration.
     */
    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->dropColumn(['ticket_number', 'assigned_to_user_id', 'sla_due_at', 'resolved_at']);
        });
    }
};
