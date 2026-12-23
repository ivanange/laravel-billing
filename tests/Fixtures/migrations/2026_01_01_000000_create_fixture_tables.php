<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Ivanange\Billing\Tests\Fixtures\User;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            User::keyColumn($table);
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->timestamps();
        });

        foreach (['members', 'companies'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                User::keyColumn($table);
                $table->string('name');
                $table->timestamps();
            });
        }
    }
};
