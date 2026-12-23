<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tally_payments', function (Blueprint $table) {
            // What was asked for, when staff accepted another amount ("amount" is what was received).
            $table->unsignedBigInteger('expected_amount')->nullable()->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('tally_payments', function (Blueprint $table) {
            $table->dropColumn('expected_amount');
        });
    }
};
