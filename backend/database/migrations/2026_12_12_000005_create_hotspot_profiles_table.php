<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hotspot_profiles', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('profile_id')->nullable()->index();
            $table->unsignedInteger('tenant_id')->index();
            $table->string('name', 128)->nullable();
            $table->integer('validity_seconds')->nullable();
            $table->integer('data_limit_bytes')->nullable();
            $table->integer('rate_limit_down_kbps')->nullable();
            $table->integer('rate_limit_up_kbps')->nullable();
            $table->decimal('price_bdt', 10, 2)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hotspot_profiles');
    }
};
