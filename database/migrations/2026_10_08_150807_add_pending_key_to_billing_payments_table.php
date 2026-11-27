<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which purchase a pending payment is an attempt at — its subscription
     * and the period that comes next (`Subscription::nextPeriodKey()`) — held
     * only while it is Pending. The unique index lets at most one pending
     * payment hold a key: the one checkout open for that period. Every other
     * row carries null, which the index never compares, so the history keeps
     * as many payments per subscription as it had.
     *
     * A nullable unique column rather than a partial index, like
     * `tax_deadlines.current_key`: it behaves the same on PostgreSQL and on
     * SQLite.
     *
     * Existing rows are left null: a payment opened before this column
     * blocks nothing and is never reused, and still settles as before.
     */
    public function up(): void
    {
        Schema::table('billing_payments', function (Blueprint $table) {
            $table->string('pending_key')->nullable()->unique()->after('reference');
        });
    }

    public function down(): void
    {
        Schema::table('billing_payments', function (Blueprint $table) {
            $table->dropUnique(['pending_key']);
            $table->dropColumn('pending_key');
        });
    }
};
