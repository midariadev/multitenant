<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * What billing has to tell a person — a refund recorded, a refund Polar
     * now says is smaller, a dispute, an order that disagrees with its
     * refunds — written down before it is said, so saying it can fail and be
     * tried again. A refund and its alert are inserted in the same
     * transaction (`RecordBillingPaymentRefund`): either both are there or
     * neither is, and an alert whose delivery died is sent by the next
     * `billing:deliver-alerts`.
     *
     * The occurrence comes from the domain — the order and the exact amount,
     * the dispute and its status — and its hash is unique, so a webhook and
     * the reconciliation finding the same thing write one row between them,
     * and a repeated report writes none.
     *
     * The table is new: nothing alerted through it before this migration.
     */
    public function up(): void
    {
        Schema::create('billing_alerts', function (Blueprint $table) {
            $table->ulid('id')->primary();

            // 64 hex characters, always. The atomic guarantee lives here.
            $table->char('idempotency_key', 64)->unique();
            $table->string('kind');
            // The readable key the hash is of, kept for diagnosis.
            $table->string('occurrence', 500);

            $table->string('provider')->nullable();
            $table->foreignUlid('billing_payment_id')->nullable()->constrained()->nullOnDelete();

            // The log line, the text reported to the error tracker, and the
            // ids and amounts behind them — never the customer.
            $table->string('summary', 500);
            $table->text('message');
            $table->json('context')->nullable();

            $table->unsignedInteger('attempts')->default(0);
            // Not sent before this, so a failed delivery backs off.
            $table->timestamp('available_at');
            // When the current sender took it; an old claim is a sender that died.
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            // What the delivery sweep asks.
            $table->index(['sent_at', 'available_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('billing_alerts');
    }
};
