<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Webhooks may name a payment by the provider's own id (external_id), so it
 * must identify one payment per gateway instance. NULLs (offline payments)
 * stay allowed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table($this->payments(), function (Blueprint $table) {
            $table->unique(['gateway_instance_id', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::table($this->payments(), function (Blueprint $table) {
            $table->dropUnique(['gateway_instance_id', 'external_id']);
        });
    }

    /** The table's name before or after the 2026_12_23_000001 rename. The column tells our table from an app's own. */
    private function payments(): string
    {
        return Schema::hasColumn('tally_payments', 'gateway_instance_id') ? 'tally_payments' : 'billing_payments';
    }
};
