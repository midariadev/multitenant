<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a payment's total is made of (`SubscriptionCharge`): the plan's price
 * before taxes, the taxes on it, and the tax decision it was charged by.
 * `amount` stays the total the provider collects, so every check that
 * compares it with the provider's report is unchanged.
 *
 * Additive and nullable: payments opened before taxes were worked out carry
 * none of it, and are never given a breakdown they were not charged by.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_payments', function (Blueprint $table) {
            $table->unsignedBigInteger('base_amount')->nullable()->after('amount');
            $table->unsignedBigInteger('tax_amount')->nullable()->after('base_amount');
            $table->string('tax_regime', 16)->nullable()->after('tax_amount');
            $table->unsignedInteger('tax_rate_basis_points')->nullable()->after('tax_regime');
            $table->string('tax_version', 64)->nullable()->after('tax_rate_basis_points');
        });
    }

    public function down(): void
    {
        Schema::table('billing_payments', function (Blueprint $table) {
            $table->dropColumn(['base_amount', 'tax_amount', 'tax_regime', 'tax_rate_basis_points', 'tax_version']);
        });
    }
};
