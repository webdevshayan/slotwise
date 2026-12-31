<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-date availability overrides (blackouts). `is_off` = day off and
     * takes precedence over `custom_window`; a `custom_window` (JSON array of
     * {start,end} windows, stored as TEXT) replaces the weekly template —
     * breaks are the gaps between its windows (contracts/data.md).
     */
    public function up(): void
    {
        Schema::create('availability_exceptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->boolean('is_off')->default(false);
            $table->text('custom_window')->nullable();
            $table->timestamps();

            $table->index('tenant_id');
            $table->unique(['tenant_id', 'staff_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('availability_exceptions');
    }
};
