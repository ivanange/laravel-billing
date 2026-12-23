<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Ivanange\Billing\Support\KeyType;

/**
 * cancelled_*: who stopped the subscription, when and why.
 * switched_from_id: the subscription this one took over from (plan change).
 * original_ends_on: only on a period cut short by "cancel now": its old end.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tally_subscriptions', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable();
            KeyType::user($table, 'cancelled_by')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->foreignId('switched_from_id')->nullable()->constrained('tally_subscriptions')->nullOnDelete();
        });

        Schema::table('tally_coverage_periods', function (Blueprint $table) {
            $table->date('original_ends_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tally_coverage_periods', function (Blueprint $table) {
            $table->dropColumn('original_ends_on');
        });

        Schema::table('tally_subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('switched_from_id');
        });

        Schema::table('tally_subscriptions', function (Blueprint $table) {
            $table->dropColumn(['cancelled_at', 'cancelled_by', 'cancel_reason']);
        });
    }
};
