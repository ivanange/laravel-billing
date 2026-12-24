<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * receipt_*: the number of a confirmed payment's receipt and what it said when
 * it was issued. tally_sequences: the last number given in each series.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tally_sequences', function (Blueprint $table) {
            $table->id();
            $table->string('key', 64)->unique();
            $table->unsignedBigInteger('last');
        });

        Schema::table('tally_payments', function (Blueprint $table) {
            $table->string('receipt_number', 64)->nullable()->unique();
            $table->timestamp('receipt_issued_at')->nullable();
            $table->json('receipt')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tally_payments', function (Blueprint $table) {
            $table->dropUnique(['receipt_number']);
        });

        Schema::table('tally_payments', function (Blueprint $table) {
            $table->dropColumn(['receipt_number', 'receipt_issued_at', 'receipt']);
        });

        Schema::dropIfExists('tally_sequences');
    }
};
