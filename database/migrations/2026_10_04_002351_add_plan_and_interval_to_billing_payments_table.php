<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a payment bought becomes columns: the plan and the interval it
     * charged for. They used to ride in `metadata`, which a provider's report
     * is merged into — no place for the one thing activation depends on.
     *
     * Rows that already exist are filled in before the columns become
     * required: from the `plan`/`interval` the checkout wrote into their
     * metadata, read here and only here, or else from the subscription they
     * belong to. A row neither can explain stops the migration rather than
     * being guessed at.
     */
    public function up(): void
    {
        Schema::table('billing_payments', function (Blueprint $table) {
            $table->foreignUlid('plan_id')->nullable()->after('subscription_id')->constrained()->restrictOnDelete();
            $table->string('interval')->nullable()->after('plan_id');
        });

        $plans = DB::table('plans')->pluck('id', 'code');
        $legacy = (array) config('multitenant-billing.legacy_plans', []);

        $payments = DB::table('billing_payments')
            ->join('subscriptions', 'subscriptions.id', '=', 'billing_payments.subscription_id')
            ->get(['billing_payments.id', 'billing_payments.metadata', 'subscriptions.plan_id as subscription_plan_id', 'subscriptions.interval as subscription_interval']);

        foreach ($payments as $payment) {
            $metadata = is_string($payment->metadata) ? (array) json_decode($payment->metadata, true) : [];
            $code = is_string($metadata['plan'] ?? null) ? ($legacy[$metadata['plan']] ?? $metadata['plan']) : null;
            $interval = is_string($metadata['interval'] ?? null) ? $metadata['interval'] : null;

            DB::table('billing_payments')->where('id', $payment->id)->update([
                'plan_id' => ($code === null ? null : ($plans[$code] ?? null)) ?? $payment->subscription_plan_id,
                'interval' => $interval ?? $payment->subscription_interval,
            ]);
        }

        $unexplained = DB::table('billing_payments')->whereNull('plan_id')->orWhereNull('interval')->count();

        if ($unexplained > 0) {
            throw new RuntimeException("{$unexplained} billing payment(s) say neither in their metadata nor through their subscription which plan and interval they paid for. Fill them in by hand and migrate again.");
        }

        Schema::table('billing_payments', function (Blueprint $table) {
            $table->ulid('plan_id')->nullable(false)->change();
            $table->string('interval')->nullable(false)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('billing_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_id');
            $table->dropColumn('interval');
        });
    }
};
