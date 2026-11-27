<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The time a subscription was granted, one row per grant — the trial a business
     * starts with, the interval a payment bought, the interval an operator gave
     * by hand — and what paid for it. The one place a payment meets the time it
     * bought: a paid coverage names its payment, and a payment is named by one
     * coverage at most (unique), since one approval runs one activation, which
     * grants one interval.
     *
     * Grants are appended and never rewritten. The one exception is a trial
     * cut short when the business is activated before it ends (`ended_at`): every
     * other grant made while time is running starts where that time ends, so
     * none ever overlaps another. That is held by the subscription row's lock
     * and checked by `billing:verify-subscription-periods`; two grants of paid
     * or given time starting at the same instant are refused here as well.
     *
     * The checks hold where the database can (PostgreSQL), where SQLite cannot add them after table creation.
     */
    public function up(): void
    {
        Schema::create('subscription_coverages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('business_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('subscription_id')->constrained()->cascadeOnDelete();
            $table->string('source');
            $table->foreignUlid('billing_payment_id')->nullable()->unique()->constrained()->restrictOnDelete();
            // A copy of the payment's, for a paid coverage only; revenue is
            // counted from the payments or from these, never both.
            $table->unsignedBigInteger('amount')->nullable();
            $table->char('currency', 3)->nullable();
            // Null only on a reconstructed trial, whose plan was not recorded.
            $table->foreignUlid('plan_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('interval')->nullable();
            $table->timestamp('covers_from');
            $table->timestamp('covers_until');
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason')->nullable();
            $table->timestamp('granted_at');
            $table->foreignUlid('granted_in_period_id')->nullable()->constrained('subscription_periods')->nullOnDelete();
            $table->boolean('reconstructed')->default(false);
            $table->timestamps();

            $table->index(['subscription_id', 'covers_from']);
        });

        DB::statement("create unique index subscription_coverages_one_grant_per_start on subscription_coverages (subscription_id, covers_from) where source <> 'trial'");

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("alter table subscription_coverages add constraint subscription_coverages_source check (source in ('trial', 'paid', 'complimentary'))");
            DB::statement('alter table subscription_coverages add constraint subscription_coverages_dates check (covers_from < covers_until)');
            DB::statement("alter table subscription_coverages add constraint subscription_coverages_paid_by_one_payment check ((source = 'paid') = (billing_payment_id is not null))");
            DB::statement("alter table subscription_coverages add constraint subscription_coverages_paid_amount check ((source = 'paid' and amount is not null and currency is not null) or (source <> 'paid' and amount is null and currency is null))");
            DB::statement("alter table subscription_coverages add constraint subscription_coverages_only_trial_ends_early check (ended_at is null or (source = 'trial' and ended_at >= covers_from and ended_at < covers_until and end_reason is not null))");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('subscription_coverages');
    }
};
