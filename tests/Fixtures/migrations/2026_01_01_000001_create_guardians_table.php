<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Ivanange\Billing\Tests\Fixtures\Company;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guardians', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Company::keyType() === 'int' ? $table->foreignId('company_id')->nullable() : $table->string('company_id', 36)->nullable();
            $table->string('name');
            $table->timestamps();
        });
    }
};
