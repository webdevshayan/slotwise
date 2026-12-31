<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tenants.payment_failed_at — the explicit contract addition for the
     * `invoice.payment_failed` flag (contracts/billing.md webhook flow:
     * "flag tenant, email owner"). Nullable timestamp, surfaced on the
     * billing page; cleared by the subscription sync when a subscription
     * becomes active again.
     */
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->timestamp('payment_failed_at')->nullable()->after('trial_ends_at');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn('payment_failed_at');
        });
    }
};
