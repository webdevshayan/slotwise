<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Appointments. The composite UNIQUE(tenant_id, staff_id, starts_at) is
     * layer 3 of the booking concurrency defense (ADR-003): the only
     * dialect-independent guarantee that the same staff member can never hold
     * two appointments at the same instant. It spans all statuses by design
     * (re-booking the exact instant post-cancellation is rejected; contracts/
     * data.md documents the trade-off).
     */
    public function up(): void
    {
        Schema::create('appointments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained();
            $table->foreignId('service_id')->constrained();
            $table->foreignId('client_id')->constrained();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('status')->default('booked');
            $table->string('source')->default('public');
            $table->timestamps();

            $table->index('tenant_id');
            $table->unique(['tenant_id', 'staff_id', 'starts_at']);
            $table->index(['tenant_id', 'starts_at']);
            $table->index(['tenant_id', 'client_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointments');
    }
};
