<?php

namespace Midariadev\Multitenant\Actions\Billing;

use Midariadev\Multitenant\Billing\Data\Currency;
use Midariadev\Multitenant\Billing\Enums\PaymentStatus;
use Midariadev\Multitenant\Enums\SubscriptionInterval;
use Midariadev\Multitenant\Models\BillingPayment;
use Midariadev\Multitenant\Models\Plan;
use Midariadev\Multitenant\Models\Subscription;
use Midariadev\Multitenant\Support\Billing\ChargeQuote;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Opens a pending payment for a subscription before any provider is called,
 * so the reference it is known by is the application's and already stored when the
 * checkout is created.
 */
class CreateBillingPayment
{
    /**
     * @param  Plan  $plan  What the payment buys; activation puts the subscription on it.
     * @param  SubscriptionInterval  $interval  The period the payment buys.
     * @param  string  $provider  The billing driver that will collect it.
     * @param  int  $amount  Whole units of the currency (99900 COP), never cents.
     * @param  array<string, mixed>  $metadata  Anything else worth keeping; never read to decide anything.
     * @param  string|null  $pendingKey  The period it is an attempt at (`Subscription::nextPeriodKey()`); a second pending payment for the same one is refused by the unique index.
     * @param  ChargeQuote|null  $quote  What the amount is made of (`SubscriptionCharge`); the amount and currency must be its total.
     */
    public function handle(Subscription $subscription, Plan $plan, SubscriptionInterval $interval, string $provider, int $amount, string $currency, array $metadata = [], ?string $pendingKey = null, ?ChargeQuote $quote = null): BillingPayment
    {
        if (trim($provider) === '') {
            throw new InvalidArgumentException('A billing payment needs the provider that will collect it.');
        }

        if ($amount <= 0) {
            throw new InvalidArgumentException("A billing payment amount must be positive, [{$amount}] given.");
        }

        if ($quote !== null && ($quote->total !== $amount || $quote->currency !== Currency::normalize($currency))) {
            throw new InvalidArgumentException("A billing payment must charge its quote's total, {$quote->total} {$quote->currency}; [{$amount} {$currency}] given.");
        }

        return $subscription->payments()->create([
            'plan_id' => $plan->id,
            'interval' => $interval,
            'provider' => $provider,
            'reference' => $this->newReference(),
            'pending_key' => $pendingKey,
            'amount' => $amount,
            'base_amount' => $quote?->base,
            'tax_amount' => $quote?->taxAmount(),
            'tax_regime' => $quote?->regime,
            'tax_rate_basis_points' => $quote?->rateBasisPoints,
            'tax_version' => $quote?->taxVersion,
            'currency' => Currency::normalize($currency),
            'status' => PaymentStatus::Pending,
            'metadata' => $metadata === [] ? null : $metadata,
        ]);
    }

    /**
     * `SUB-` and a ULID: unique without asking the database, and opaque — it
     * says nothing about the business or the subscription to whoever reads it on
     * the provider's side. The unique index on `reference` is the guarantee.
     */
    private function newReference(): string
    {
        return 'SUB-'.Str::ulid();
    }
}
