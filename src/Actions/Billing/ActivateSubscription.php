<?php

namespace Midariadev\Multitenant\Actions\Billing;

use Midariadev\Multitenant\Enums\SubscriptionInterval;
use Midariadev\Multitenant\Enums\SubscriptionStatus;
use Midariadev\Multitenant\Models\BillingPayment;
use Midariadev\Multitenant\Models\Business;
use Midariadev\Multitenant\Models\Plan;
use Midariadev\Multitenant\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Puts a business on a plan for one paid period: the one way a subscription
 * becomes Active, whether an operator runs `billing:activate-subscription` or
 * a provider conbusinesses a payment. Each call buys exactly one interval, so the
 * caller decides whether a period was bought — `SettleBillingPayment` only
 * calls it for the report that approved a payment, once.
 *
 * The period:
 *
 * - from now, for a subscription that is not currently paid for (a trial,
 *   one that lapsed, one past due). It never starts in the past, so a business
 *   that pays a week after its period ended is not charged for that week;
 *   what was left of a trial is not carried over. A new period starts a new
 *   monthly AI period, since `starts_at` anchors them (`Subscription::periodAt`);
 * - after the current one, for an active subscription still inside its
 *   period (paid in the renewal window, or by hand): `starts_at` stays, so
 *   the AI periods keep their anniversary, and `ends_at` moves one interval
 *   on, so the days already paid are kept.
 *
 * The business's subscription row is locked for the decision, so two activations
 * at once are applied one after the other, each to the period the other left.
 */
class ActivateSubscription
{
    public function __construct(private RecordSubscriptionPeriod $recordSubscriptionPeriod) {}

    /**
     * `$payment` is the payment that bought the period, when one did; without
     * it the period is given by hand (`complimentary`), as an operator's
     * activation is. Either way it is recorded in the subscription's history
     * (`RecordSubscriptionPeriod`) in this same transaction.
     */
    public function handle(Business $business, Plan $plan, SubscriptionInterval $interval, ?BillingPayment $payment = null): Subscription
    {
        return DB::transaction(function () use ($business, $plan, $interval, $payment): Subscription {
            $now = CarbonImmutable::now();
            $subscription = $business->subscription()->lockForUpdate()->first() ?? $business->subscription()->make();

            $isPaidFor = $this->isPaidFor($subscription, $now);
            $runningUntil = $isPaidFor ? CarbonImmutable::instance($subscription->ends_at) : null;
            [$startsAt, $endsAt] = $this->periodFor($subscription, $interval, $now, $isPaidFor);

            $subscription->fill([
                'plan_id' => $plan->id,
                'interval' => $interval,
                'status' => SubscriptionStatus::Active,
                'activated_at' => $now,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
            ])->save();

            $this->recordSubscriptionPeriod->recordActivation($subscription, $plan, $interval, $runningUntil, $now, $endsAt, $payment);

            return $subscription;
        });
    }

    private function isPaidFor(Subscription $subscription, CarbonImmutable $now): bool
    {
        return $subscription->exists
            && $subscription->isActive()
            && $subscription->starts_at !== null
            && $subscription->ends_at?->isAfter($now) === true;
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function periodFor(Subscription $subscription, SubscriptionInterval $interval, CarbonImmutable $now, bool $isPaidFor): array
    {
        if (! $isPaidFor) {
            return [$now, $now->addMonthsNoOverflow($interval->months())];
        }

        $start = CarbonImmutable::instance($subscription->starts_at);
        $end = CarbonImmutable::instance($subscription->ends_at);

        return [$start, $this->extended($start, $end, $interval)];
    }

    /**
     * One interval past `$end`, counted from the anchor as `periodAt` counts
     * months — a period that started on 31 January ends on 28 February and
     * the next on 31 March, not on the 28th again. Never earlier than one
     * interval after `$end` itself, so a period whose end is not on the
     * anchor's day loses no paid day either.
     */
    private function extended(CarbonImmutable $start, CarbonImmutable $end, SubscriptionInterval $interval): CarbonImmutable
    {
        $months = (int) $start->diffInMonths($end);

        // diffInMonths can land one off around month ends.
        while ($months > 0 && $start->addMonthsNoOverflow($months)->greaterThan($end)) {
            $months--;
        }

        while ($start->addMonthsNoOverflow($months + 1)->lessThanOrEqualTo($end)) {
            $months++;
        }

        return $start->addMonthsNoOverflow($months + $interval->months())
            ->max($end->addMonthsNoOverflow($interval->months()));
    }
}
