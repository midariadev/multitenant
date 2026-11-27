<?php

use Midariadev\Multitenant\Billing\Enums\PaymentStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the payment bought a period of its subscription. An approved
     * payment without it was charged for a period another payment had already
     * paid, so it is owed back (`BillingPayment::isRefundDue()`).
     */
    public function up(): void
    {
        Schema::table('billing_payments', function (Blueprint $table) {
            $table->timestamp('applied_at')->nullable()->after('paid_at');
        });

        // Every approval so far activated its subscription: that was the
        // only thing an approval could do.
        DB::table('billing_payments')
            ->where('status', PaymentStatus::Approved->value)
            ->update(['applied_at' => DB::raw('coalesce(paid_at, updated_at)')]);
    }

    public function down(): void
    {
        Schema::table('billing_payments', function (Blueprint $table) {
            $table->dropColumn('applied_at');
        });
    }
};
