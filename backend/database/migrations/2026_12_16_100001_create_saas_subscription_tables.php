<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saas_plans', function (Blueprint $table) {
            $table->uuid('plan_id')->primary();
            $table->string('name', 128);
            $table->string('slug', 64)->unique();
            $table->string('description', 512)->nullable();
            $table->decimal('monthly_price_bdt', 12, 2);
            $table->decimal('annual_price_bdt', 12, 2)->nullable();
            $table->json('features')->nullable();
            $table->json('limits')->nullable();
            $table->string('billing_cycle', 16)->default('monthly');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_public')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'is_public']);
        });

        Schema::create('saas_subscriptions', function (Blueprint $table) {
            $table->uuid('subscription_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->uuid('plan_id');
            $table->uuid('subscriber_id')->nullable()->index();
            $table->string('status', 32)->default('pending');
            $table->decimal('current_price_bdt', 12, 2);
            $table->string('billing_cycle', 16)->default('monthly');
            $table->dateTime('current_period_start');
            $table->dateTime('current_period_end');
            $table->dateTime('trial_ends_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancel_reason', 256)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('plan_id')->references('plan_id')->on('saas_plans');
            $table->index(['tenant_id', 'status']);
            $table->index(['subscriber_id', 'status']);
            $table->index(['current_period_end', 'status']);
        });

        Schema::create('saas_usage_records', function (Blueprint $table) {
            $table->uuid('usage_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->uuid('subscription_id');
            $table->string('metric_name', 64);
            $table->decimal('quantity', 15, 4);
            $table->string('unit', 16)->default('count');
            $table->dateTime('recorded_at');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('subscription_id')->references('subscription_id')->on('saas_subscriptions');
            $table->index(['tenant_id', 'subscription_id', 'metric_name', 'recorded_at']);
        });

        Schema::create('saas_invoices', function (Blueprint $table) {
            $table->uuid('invoice_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->uuid('subscription_id');
            $table->decimal('subtotal_bdt', 12, 2);
            $table->decimal('tax_bdt', 12, 2)->default(0);
            $table->decimal('total_bdt', 12, 2);
            $table->string('currency', 3)->default('BDT');
            $table->string('status', 32)->default('draft');
            $table->dateTime('issued_at')->nullable();
            $table->dateTime('due_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->json('line_items')->nullable();
            $table->timestamps();

            $table->foreign('subscription_id')->references('subscription_id')->on('saas_subscriptions');
            $table->index(['tenant_id', 'subscription_id', 'status']);
            $table->index(['tenant_id', 'issued_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saas_invoices');
        Schema::dropIfExists('saas_usage_records');
        Schema::dropIfExists('saas_subscriptions');
        Schema::dropIfExists('saas_plans');
    }
};
