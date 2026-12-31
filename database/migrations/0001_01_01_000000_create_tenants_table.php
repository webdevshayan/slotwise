<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tenants are the root of the tenancy tree; every other tenant-owned
     * table carries a tenant_id FK into this table (contracts/data.md).
     */
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('plan')->default('none');
            $table->string('stripe_id')->nullable()->unique();
            $table->timestamp('trial_ends_at')->nullable();
            $table->string('timezone')->default('UTC');
            $table->string('currency')->default('usd');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
