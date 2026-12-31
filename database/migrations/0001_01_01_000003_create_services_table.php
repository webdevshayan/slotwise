<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bookable service definitions (name, duration, price in minor units,
     * per-service buffer). Names may repeat within a tenant on purpose —
     * no uniqueness beyond tenant scoping (contracts/data.md).
     */
    public function up(): void
    {
        Schema::create('services', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->unsignedInteger('duration_min');
            $table->unsignedInteger('price');
            $table->unsignedInteger('buffer_min')->default(0);
            $table->timestamps();

            $table->index('tenant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('services');
    }
};
