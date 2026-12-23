<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Ivanange\Billing\Support\KeyType;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table($this->payments(), function (Blueprint $table) {
            $table->timestamp('failed_at')->nullable()->after('void_reason');
            $table->string('failure_reason', 64)->nullable()->after('failed_at');
            $table->timestamp('refunded_at')->nullable()->after('failure_reason');
            KeyType::user($table, 'refunded_by')->nullable()->after('refunded_at');
            // Webhooks and returns look payments up by (instance, reference).
            $table->index(['gateway_instance_id', 'reference']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table($this->payments(), function (Blueprint $table) {
            // MySQL dropped the foreign key's own index when this one replaced it, and needs one back.
            if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->index('gateway_instance_id', $this->payments().'_gateway_instance_id_foreign');
            }
            $table->dropIndex(['gateway_instance_id', 'reference']);
            $table->dropIndex(['status', 'created_at']);
            $table->dropColumn(['failed_at', 'failure_reason', 'refunded_at', 'refunded_by']);
        });
    }

    /** The table's name before or after the 2026_12_23_000001 rename. The column tells our table from an app's own. */
    private function payments(): string
    {
        return Schema::hasColumn('tally_payments', 'gateway_instance_id') ? 'tally_payments' : 'billing_payments';
    }
};
