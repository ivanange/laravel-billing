<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Ivanange\Billing\Support\KeyType;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tally_gateway_instances', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('provider', 64)->index();
            $table->text('credentials')->nullable();
            $table->json('settings')->nullable();
            $table->json('enabled_methods')->nullable();
            $table->json('currencies')->nullable();
            $table->boolean('is_active')->default(false);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('tally_calendars', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('tally_calendar_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calendar_id')->constrained('tally_calendars')->cascadeOnDelete();
            $table->string('label');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->timestamps();
        });

        Schema::create('tally_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->char('currency', 3);
            $table->unsignedSmallInteger('grace_days')->default(0);
            $table->string('billable_type')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('tally_plan_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('tally_plans')->cascadeOnDelete();
            $table->string('label');
            $table->string('duration_unit', 16)->nullable();
            $table->unsignedSmallInteger('duration_count')->nullable();
            $table->foreignId('calendar_id')->nullable()->constrained('tally_calendars')->nullOnDelete();
            $table->unsignedBigInteger('amount');
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('tally_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('tally_plans')->restrictOnDelete();
            KeyType::morphs($table, 'billable');
            KeyType::morphs($table, 'payer', nullable: true);
            $table->foreignId('gateway_instance_id')->nullable()->constrained('tally_gateway_instances')->restrictOnDelete();
            $table->string('status', 16)->default('active');
            $table->date('paid_until')->nullable()->index();
            $table->date('expiry_notified_for')->nullable();
            $table->date('lapse_notified_for')->nullable();
            $table->timestamps();
            $table->unique(['plan_id', 'billable_type', 'billable_id']);
        });

        Schema::create('tally_coverage_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained('tally_subscriptions')->restrictOnDelete();
            KeyType::morphs($table, 'billable');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->date('grace_ends_on');
            $table->string('label')->nullable();
            $table->unsignedBigInteger('amount');
            $table->char('currency', 3);
            $table->string('status', 16)->index();
            $table->timestamps();
            $table->index(['subscription_id', 'status']);
            $table->index(['status', 'starts_on', 'grace_ends_on']);
        });

        Schema::create('tally_payments', function (Blueprint $table) {
            $table->id();
            KeyType::morphs($table, 'payer', nullable: true);
            $table->foreignId('gateway_instance_id')->constrained('tally_gateway_instances')->restrictOnDelete();
            $table->string('method', 64);
            $table->unsignedBigInteger('amount');
            $table->char('currency', 3);
            $table->string('status', 16)->index();
            $table->date('paid_on');
            $table->string('reference')->nullable()->index();
            $table->string('external_id')->nullable()->index();
            $table->string('proof_path')->nullable();
            $table->text('notes')->nullable();
            KeyType::user($table, 'recorded_by')->nullable();
            KeyType::user($table, 'confirmed_by')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            KeyType::user($table, 'voided_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
        });

        Schema::create('tally_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('tally_payments')->restrictOnDelete();
            $table->foreignId('coverage_period_id')->constrained('tally_coverage_periods')->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // Rolling back the 2026_12_23_000001 rename has already restored the old names.
        $prefix = Schema::hasColumn('tally_payments', 'gateway_instance_id') ? 'tally_' : 'billing_';

        foreach ([
            'payment_allocations',
            'payments',
            'coverage_periods',
            'subscriptions',
            'plan_prices',
            'plans',
            'calendar_periods',
            'calendars',
            'gateway_instances',
        ] as $table) {
            Schema::dropIfExists($prefix.$table);
        }
    }
};
