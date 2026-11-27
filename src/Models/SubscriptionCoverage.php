<?php

namespace Midariadev\Multitenant\Models;

use Midariadev\Multitenant\Enums\SubscriptionCoverageSource;
use Midariadev\Multitenant\Enums\SubscriptionInterval;
use Midariadev\Multitenant\Enums\SubscriptionPeriodClosure;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One grant of time to a subscription and what paid for it: the trial, the
 * interval one payment bought, or one an operator gave by hand. Written by
 * `RecordSubscriptionPeriod` in the transaction, and under the subscription
 * lock, of the activation that granted it; appended, never rewritten — but
 * for a trial cut short by an activation (`ended_at`).
 *
 * Covers `[covers_from, end())`. A grant made while time is running starts
 * where that time ends — possibly in the future — so a subscription's grants
 * follow one another without overlapping. A paid one names its payment and
 * carries a copy of its amount and currency, checked against it by
 * `VerifySubscriptionPeriods`; revenue is counted from one or the other,
 * never from both (`Midariadev\Multitenant\Support\Billing\CoverageLedger`).
 *
 * Platform data about a business's billing, like `Subscription`: no `BusinessScope`.
 *
 * @property string $id
 * @property string $business_id
 * @property string $subscription_id
 * @property SubscriptionCoverageSource $source
 * @property string|null $billing_payment_id
 * @property int|null $amount
 * @property string|null $currency
 * @property string|null $plan_id
 * @property SubscriptionInterval|null $interval
 * @property Carbon $covers_from
 * @property Carbon $covers_until
 * @property Carbon|null $ended_at
 * @property SubscriptionPeriodClosure|null $end_reason
 * @property Carbon $granted_at
 * @property string|null $granted_in_period_id
 * @property bool $reconstructed
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['business_id', 'subscription_id', 'source', 'billing_payment_id', 'amount', 'currency', 'plan_id', 'interval', 'covers_from', 'covers_until', 'ended_at', 'end_reason', 'granted_at', 'granted_in_period_id', 'reconstructed'])]
class SubscriptionCoverage extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'source' => SubscriptionCoverageSource::class,
            'amount' => 'integer',
            'interval' => SubscriptionInterval::class,
            'covers_from' => 'datetime',
            'covers_until' => 'datetime',
            'ended_at' => 'datetime',
            'end_reason' => SubscriptionPeriodClosure::class,
            'granted_at' => 'datetime',
            'reconstructed' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Subscription, $this>
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /**
     * @return BelongsTo<BillingPayment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(BillingPayment::class, 'billing_payment_id');
    }

    /**
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * The commercial period the grant opened or extended — a trace only: the
     * time it covers may run on into a later period, on another plan.
     *
     * @return BelongsTo<SubscriptionPeriod, $this>
     */
    public function grantedInPeriod(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPeriod::class, 'granted_in_period_id');
    }

    /**
     * Where the time actually ended: the grant's own end, or earlier for a
     * trial an activation cut short.
     */
    public function end(): CarbonInterface
    {
        return $this->ended_at ?? $this->covers_until;
    }

    public function isPaid(): bool
    {
        return $this->source === SubscriptionCoverageSource::Paid;
    }
}
