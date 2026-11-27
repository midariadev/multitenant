<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per attempt to collect money for a subscription, whatever the
     * provider. The constraints are what make it idempotent, not the code
     * that writes it:
     *
     * - `reference` is the application's own and is unique: one reference, one attempt.
     * - `(provider, provider_payment_id)` is unique, so the same payment
     *   reported twice lands on the same row. It is per provider because two
     *   providers may hand out the same id; rows still waiting for an id hold
     *   null, which the index lets through.
     */
    public function up(): void
    {
        Schema::create('billing_payments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // A payment is accounting evidence: the subscription it paid for
            // cannot be deleted from under it.
            $table->foreignUlid('subscription_id')->constrained()->restrictOnDelete();
            $table->string('provider');
            $table->string('provider_payment_id')->nullable();
            $table->string('reference')->unique();
            // Whole units of the currency (99900 COP), never cents.
            $table->unsignedBigInteger('amount');
            $table->char('currency', 3);
            $table->string('status');
            $table->json('metadata')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_payment_id']);
            $table->index('subscription_id');
            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('billing_payments');
    }
};
