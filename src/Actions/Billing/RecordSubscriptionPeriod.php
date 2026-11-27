<?php

namespace Midariadev\Multitenant\Actions\Billing;

use Midariadev\Multitenant\Enums\SubscriptionCoverageSource;
use Midariadev\Multitenant\Enums\SubscriptionInterval;
use Midariadev\Multitenant\Enums\SubscriptionPeriodClosure;
use Midariadev\Multitenant\Enums\SubscriptionPeriodKind;
use Midariadev\Multitenant\Models\BillingPayment;
use Midariadev\Multitenant\Models\Plan;
use Midariadev\Multitenant\Models\Subscription;
use Midariadev\Multitenant\Models\SubscriptionCoverage;
use Midariadev\Multitenant\Models\SubscriptionPeriod;
use Carbon\CarbonImmutable;

/**
 * Keeps a subscription's history in step with the changes made to it: its
 * commercial periods (`SubscriptionPeriod`) and the time it was granted
 * (`SubscriptionCoverage`). Never called on its own: each caller already holds
 * the transaction and the subscription row's lock that make the change, so
 * both are written with the change they record or not at all, and two
 * changes at once are recorded one after the other.
 *
 * Periods — what the business was on:
 *
 *   - a new business opens a `trial` period, from the subscription's start to the
 *     end of its trial;
 *   - an activation that adds time to time still running, on the same plan
 *     and interval, extends the open period, whether a payment or an operator
 *     made it: nothing changed commercially;
 *   - any other activation — from a trial, after time ran out, or onto another
 *     plan or interval — closes the open period and opens one from now, its
 *     `kind` saying how it began (`paid` or `complimentary`);
 *   - expiry closes the open period where its time ended.
 *
 * Coverages — what each stretch of time came from:
 *
 *   - a new business is granted its trial;
 *   - an activation grants one interval: `paid`, naming its payment, or
 *     `complimentary` without one. Granted while time is running, it starts
 *     where that time ends — the subscription's `ends_at` before it — so the
 *     time already paid stays paid, whatever plan the business moves to, and only
 *     the interval added is the activation's. Otherwise it starts now;
 *   - an activation before the trial is over cuts the trial at that moment,
 *     the one grant ever rewritten. Time that ran out stays as it was: a gap
 *     before a late payment is simply not covered.
 *
 * A period is closed as `expired` at its own end when that end has passed,
 * and as `superseded` at the moment another took over otherwise.
 */
class RecordSubscriptionPeriod
{
    /**
     * The trial a new business starts with.
     */
    public function openTrial(Subscription $subscription): SubscriptionPeriod
    {
        $plan = $subscription->plan()->firstOrFail();
        $startsAt = CarbonImmutable::instance($subscription->starts_at ?? now());
        $endsAt = $subscription->trial_ends_at === null ? null : CarbonImmutable::instance($subscription->trial_ends_at);

        $period = $this->open($subscription, $plan, $subscription->interval, SubscriptionPeriodKind::Trial, $startsAt, $endsAt);

        if ($endsAt !== null && $startsAt->lessThan($endsAt)) {
            $this->grant($subscription, $period, SubscriptionCoverageSource::Trial, $plan, null, $startsAt, $endsAt, $startsAt, null);
        }

        return $period;
    }

    /**
     * An activation `ActivateSubscription` just applied. `$runningUntil` is
     * the end of the time still running that it added to — null when none was
     * — and `$endsAt` the subscription's new end.
     */
    public function recordActivation(Subscription $subscription, Plan $plan, SubscriptionInterval $interval, ?CarbonImmutable $runningUntil, CarbonImmutable $now, CarbonImmutable $endsAt, ?BillingPayment $payment): SubscriptionPeriod
    {
        $open = $this->openPeriodOf($subscription);

        if ($runningUntil !== null
            && $open !== null
            && $open->kind !== SubscriptionPeriodKind::Trial
            && $open->plan_id === $plan->id
            && $open->interval === $interval) {
            $open->forceFill(['ends_at' => $endsAt])->save();

            $period = $open;
        } else {
            if ($open !== null) {
                $this->close($open, $now);
            }

            $kind = $payment === null ? SubscriptionPeriodKind::Complimentary : SubscriptionPeriodKind::Paid;
            $period = $this->open($subscription, $plan, $interval, $kind, $now, $endsAt);
        }

        $this->cutTrial($subscription, $now);

        $this->grant(
            $subscription,
            $period,
            $payment === null ? SubscriptionCoverageSource::Complimentary : SubscriptionCoverageSource::Paid,
            $plan,
            $interval,
            $runningUntil ?? $now,
            $endsAt,
            $now,
            $payment,
        );

        return $period;
    }

    /**
     * The subscription expired: its open period ends where its time did. The
     * coverages are left as they were — the time they granted was granted.
     */
    public function closeExpired(Subscription $subscription): void
    {
        $open = $this->openPeriodOf($subscription);

        if ($open === null) {
            return;
        }

        $open->forceFill([
            'closed_at' => $open->ends_at ?? $subscription->ends_at ?? now(),
            'closed_reason' => SubscriptionPeriodClosure::Expired,
        ])->save();
    }

    private function openPeriodOf(Subscription $subscription): ?SubscriptionPeriod
    {
        return SubscriptionPeriod::query()
            ->where('subscription_id', $subscription->id)
            ->whereNull('closed_at')
            ->first();
    }

    private function close(SubscriptionPeriod $period, CarbonImmutable $now): void
    {
        $ended = $period->ends_at !== null && $period->ends_at->lessThanOrEqualTo($now);

        $period->forceFill([
            'closed_at' => $ended ? $period->ends_at : $now,
            'closed_reason' => $ended ? SubscriptionPeriodClosure::Expired : SubscriptionPeriodClosure::Superseded,
        ])->save();
    }

    /**
     * A trial still running when the business is activated ends there; the time
     * it had left is not carried over, as `ActivateSubscription` does not.
     */
    private function cutTrial(Subscription $subscription, CarbonImmutable $now): void
    {
        SubscriptionCoverage::query()
            ->where('subscription_id', $subscription->id)
            ->where('source', SubscriptionCoverageSource::Trial)
            ->whereNull('ended_at')
            ->where('covers_until', '>', $now)
            ->get()
            ->each(fn (SubscriptionCoverage $trial) => $trial->forceFill([
                'ended_at' => $now->max($trial->covers_from),
                'end_reason' => SubscriptionPeriodClosure::Superseded,
            ])->save());
    }

    private function open(Subscription $subscription, Plan $plan, SubscriptionInterval $interval, SubscriptionPeriodKind $kind, CarbonImmutable $startsAt, ?CarbonImmutable $endsAt): SubscriptionPeriod
    {
        return SubscriptionPeriod::query()->create([
            'subscription_id' => $subscription->id,
            'business_id' => $subscription->business_id,
            'plan_id' => $plan->id,
            'interval' => $interval,
            'kind' => $kind,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'ai_credits' => $plan->ai_credits,
        ]);
    }

    private function grant(Subscription $subscription, SubscriptionPeriod $period, SubscriptionCoverageSource $source, Plan $plan, ?SubscriptionInterval $interval, CarbonImmutable $from, CarbonImmutable $until, CarbonImmutable $grantedAt, ?BillingPayment $payment): SubscriptionCoverage
    {
        return SubscriptionCoverage::query()->create([
            'business_id' => $subscription->business_id,
            'subscription_id' => $subscription->id,
            'source' => $source,
            'billing_payment_id' => $payment?->id,
            'amount' => $payment?->amount,
            'currency' => $payment?->currency,
            'plan_id' => $plan->id,
            'interval' => $interval,
            'covers_from' => $from,
            'covers_until' => $until,
            'granted_at' => $grantedAt,
            'granted_in_period_id' => $period->id,
        ]);
    }
}
