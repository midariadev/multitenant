<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The commercial history a subscription row cannot keep: it is one row per
 * business, rewritten on every change. A period is one stretch on one plan and
 * interval — the trial, or the time after an activation — with the credits it
 * ran on. A period is open until another takes over or its time runs out
 * (`closed_at`); at most one is open per subscription, which a partial unique
 * index holds (the same statement on SQLite and PostgreSQL).
 *
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_periods', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('subscription_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('business_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('plan_id')->constrained()->restrictOnDelete();
            $table->string('interval');
            $table->string('kind');
            // Null only on a reconstructed period whose bound is not known.
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            // The plan's monthly AI credits when the period opened.
            $table->unsignedInteger('ai_credits');
            $table->timestamp('closed_at')->nullable();
            $table->string('closed_reason')->nullable();
            $table->boolean('reconstructed')->default(false);
            $table->timestamps();

            $table->index(['subscription_id', 'starts_at']);
        });

        DB::statement('create unique index subscription_periods_one_open on subscription_periods (subscription_id) where closed_at is null');

    }

    public function down(): void
    {

        Schema::dropIfExists('subscription_periods');
    }
};
