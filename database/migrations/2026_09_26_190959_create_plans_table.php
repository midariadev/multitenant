<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // What the application sells. Platform data, shared by every business, so it
        // carries no business_id and no BusinessScope.
        Schema::create('plans', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('code')->unique();
            $table->string('name');
            // Whole units of `currency`: Colombian pesos have no decimals.
            $table->unsignedBigInteger('monthly_price');
            $table->string('currency', 3);
            $table->unsignedInteger('max_users');
            // The AI credits included in every monthly period.
            $table->unsignedInteger('ai_credits');
            // A tier, never a model: `ai.model_policy` maps one to the other.
            $table->string('ai_model_tier');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('plan_features', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('plan_id')->constrained()->cascadeOnDelete();
            $table->string('feature');
            $table->boolean('enabled')->default(false);
            $table->timestamps();

            $table->unique(['plan_id', 'feature']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('plan_features');
        Schema::dropIfExists('plans');
    }
};
