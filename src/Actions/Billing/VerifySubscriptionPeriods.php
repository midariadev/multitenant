<?php

namespace Midariadev\Multitenant\Actions\Billing;

use Midariadev\Multitenant\Enums\SubscriptionCoverageSource;
use Midariadev\Multitenant\Enums\SubscriptionPeriodKind;
use Midariadev\Multitenant\Enums\SubscriptionStatus;
use Midariadev\Multitenant\Models\BillingPayment;
use Midariadev\Multitenant\Models\Subscription;
use Midariadev\Multitenant\Models\SubscriptionCoverage;
use Midariadev\Multitenant\Models\SubscriptionPeriod;
use Midariadev\Multitenant\Support\Billing\CoverageLedger;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Checks the subscription history — periods and coverages — against the rules
 * `RecordSubscriptionPeriod` keeps, and tells apart what is wrong from what is
 * merely old.
 *
 * An *error* breaks a rule for data the history was kept for: it means a bug
 * or a hand edit, and somebody should look. A *historical* finding is a
 * subscription, payment or request from before the history was kept that
 * could not be rebuilt with certainty (`RebuildSubscriptionPeriods`):
 * expected, and left as it is rather than guessed. Read only.
 */
class VerifySubscriptionPeriods
{
    public function __construct(private CoverageLedger $ledger) {}

    /**
     * @return array{errors: array<string, list<string>>, historical: array<string, int>}
     */
    public function handle(): array
    {
        $errors = [];
        $historical = [];

        $periods = SubscriptionPeriod::query()->orderBy('starts_at')->get()->groupBy('subscription_id')->toBase();
        $coverages = SubscriptionCoverage::query()->orderBy('covers_from')->orderBy('id')->get()->groupBy('subscription_id')->toBase();

        $this->checkSubscriptions($periods, $coverages, $errors, $historical);

        foreach ($periods as $subscriptionId => $own) {
            if ($own->whereNull('closed_at')->count() > 1) {
                $errors['more_than_one_open_period'][] = (string) $subscriptionId;
            }

            $this->checkPeriodDates($own, $errors, $historical);
        }

        $this->checkCoverages($coverages, SubscriptionPeriod::query()->get()->keyBy('id'), $errors);
        $this->checkPayments($coverages, $errors, $historical);

        return ['errors' => $errors, 'historical' => array_filter($historical)];
    }

    /**
     * A subscription in use runs in a period and inside its granted time.
     *
     * @param  Collection<array-key, EloquentCollection<int, SubscriptionPeriod>>  $periods
     * @param  Collection<array-key, EloquentCollection<int, SubscriptionCoverage>>  $coverages
     * @param  array<string, list<string>>  $errors
     * @param  array<string, int>  $historical
     */
    private function checkSubscriptions(Collection $periods, Collection $coverages, array &$errors, array &$historical): void
    {
        Subscription::query()
            ->whereIn('status', [SubscriptionStatus::Trialing, SubscriptionStatus::Active, SubscriptionStatus::PastDue])
            ->orderBy('id')
            ->each(function (Subscription $subscription) use ($periods, $coverages, &$errors, &$historical): void {
                $ownPeriods = $periods->get($subscription->id, collect());
                $ownCoverages = $coverages->get($subscription->id, collect());

                if ($ownPeriods->isEmpty()) {
                    $historical['subscription_without_periods'] = ($historical['subscription_without_periods'] ?? 0) + 1;
                } elseif (($open = $ownPeriods->whereNull('closed_at')->first()) === null) {
                    $errors['subscription_without_open_period'][] = $subscription->id;
                } elseif (($open->kind === SubscriptionPeriodKind::Trial) !== ($subscription->status === SubscriptionStatus::Trialing)
                    || $open->plan_id !== $subscription->plan_id
                    || $open->interval !== $subscription->interval) {
                    $errors['open_period_disagrees_with_subscription'][] = $subscription->id;
                }

                if ($ownCoverages->isEmpty()) {
                    $historical['subscription_without_coverages'] = ($historical['subscription_without_coverages'] ?? 0) + 1;

                    return;
                }

                if ($subscription->status === SubscriptionStatus::Trialing) {
                    $trial = $ownCoverages->firstWhere('source', SubscriptionCoverageSource::Trial);

                    if ($trial === null || $subscription->trial_ends_at === null || ! $trial->covers_until->equalTo($subscription->trial_ends_at)) {
                        $errors['coverage_disagrees_with_subscription'][] = $subscription->id;
                    }

                    return;
                }

                $granted = $ownCoverages->where('source', '!==', SubscriptionCoverageSource::Trial);
                $lastEnd = $granted->max(fn (SubscriptionCoverage $coverage): int => $coverage->end()->getTimestamp());

                if ($subscription->ends_at === null || $lastEnd !== $subscription->ends_at->getTimestamp()) {
                    $errors['coverage_disagrees_with_subscription'][] = $subscription->id;
                }

                if ($subscription->ends_at?->isFuture() === true && count($this->ledger->coveragesAt($granted, now())) !== 1) {
                    $errors['active_subscription_without_coverage'][] = $subscription->id;
                }
            });
    }

    /**
     * Each coverage well formed, paid by what it says, on the plan of the
     * period it was granted in, and none of a subscription overlapping another.
     *
     * @param  Collection<array-key, EloquentCollection<int, SubscriptionCoverage>>  $coverages
     * @param  Collection<array-key, SubscriptionPeriod>  $periodsById
     * @param  array<string, list<string>>  $errors
     */
    private function checkCoverages(Collection $coverages, Collection $periodsById, array &$errors): void
    {
        $payments = BillingPayment::query()
            ->whereIn('id', $coverages->flatten(1)->pluck('billing_payment_id')->filter()->all())
            ->get(['id', 'amount', 'currency', 'status', 'applied_at'])
            ->keyBy('id');

        foreach ($coverages as $own) {
            $previous = null;

            foreach ($own->sortBy(fn (SubscriptionCoverage $coverage): int => $coverage->covers_from->getTimestamp()) as $coverage) {
                /** @var SubscriptionCoverage $coverage */
                if (! $coverage->covers_from->lessThan($coverage->covers_until)
                    || ($coverage->ended_at !== null && ($coverage->source !== SubscriptionCoverageSource::Trial
                        || $coverage->ended_at->lessThan($coverage->covers_from)
                        || ! $coverage->ended_at->lessThan($coverage->covers_until)))) {
                    $errors['coverage_with_incoherent_dates'][] = $coverage->id;
                }

                if ($previous !== null && $coverage->covers_from->lessThan($previous->end())) {
                    $errors['overlapping_coverages'][] = $coverage->id;
                }

                $previous = $previous === null || $coverage->end()->greaterThan($previous->end()) ? $coverage : $previous;

                $payment = $coverage->billing_payment_id === null ? null : $payments->get($coverage->billing_payment_id);

                if ($coverage->isPaid()) {
                    if ($payment === null) {
                        $errors['paid_coverage_without_payment'][] = $coverage->id;
                    } elseif ($payment->applied_at === null) {
                        $errors['refund_due_payment_with_coverage'][] = $payment->id;
                    } elseif ($coverage->amount !== $payment->amount || $coverage->currency !== $payment->currency) {
                        $errors['paid_coverage_amount_mismatch'][] = $coverage->id;
                    }
                } elseif ($coverage->billing_payment_id !== null || $coverage->amount !== null || $coverage->currency !== null) {
                    $errors['unpaid_coverage_counted_as_revenue'][] = $coverage->id;
                }

                $period = $coverage->granted_in_period_id === null ? null : $periodsById->get($coverage->granted_in_period_id);

                if ($period !== null && $coverage->plan_id !== null
                    && ($period->plan_id !== $coverage->plan_id || ($coverage->interval !== null && $period->interval !== $coverage->interval))) {
                    $errors['coverage_disagrees_with_its_period'][] = $coverage->id;
                }
            }
        }
    }

    /**
     * Every payment that bought time has the coverage it bought.
     *
     * @param  Collection<array-key, EloquentCollection<int, SubscriptionCoverage>>  $coverages
     * @param  array<string, list<string>>  $errors
     * @param  array<string, int>  $historical
     */
    private function checkPayments(Collection $coverages, array &$errors, array &$historical): void
    {
        $covered = $coverages->flatten(1)->pluck('billing_payment_id')->filter()->flip();

        BillingPayment::query()->whereNotNull('applied_at')->get(['id', 'subscription_id'])
            ->each(function (BillingPayment $payment) use ($coverages, $covered, &$errors, &$historical): void {
                if ($covered->has($payment->id)) {
                    return;
                }

                $coverages->has($payment->subscription_id)
                    ? $errors['applied_payment_without_coverage'][] = $payment->id
                    : $historical['applied_payment_without_coverage'] = ($historical['applied_payment_without_coverage'] ?? 0) + 1;
            });
    }

    /**
     * Each period's own dates in order, and no two of a subscription running
     * at once. A reconstructed period with a bound unknown is not judged on it.
     *
     * @param  Collection<int, SubscriptionPeriod>  $own
     * @param  array<string, list<string>>  $errors
     * @param  array<string, int>  $historical
     */
    private function checkPeriodDates(Collection $own, array &$errors, array &$historical): void
    {
        $previous = null;

        foreach ($own->sortBy(fn (SubscriptionPeriod $period): int => $period->starts_at?->getTimestamp() ?? 0) as $period) {
            if (($period->starts_at !== null && $period->ends_at !== null && $period->starts_at->greaterThan($period->ends_at))
                || ($period->starts_at !== null && $period->closed_at !== null && $period->closed_at->lessThan($period->starts_at))) {
                $errors['period_with_incoherent_dates'][] = $period->id;
            }

            $previousEnd = $previous === null ? null : ($previous->closed_at ?? $previous->ends_at);

            if ($previous !== null && $period->starts_at !== null && $previousEnd !== null && $period->starts_at->lessThan($previousEnd)) {
                $previous->reconstructed || $period->reconstructed
                    ? $historical['overlap_with_reconstructed_period'] = ($historical['overlap_with_reconstructed_period'] ?? 0) + 1
                    : $errors['overlapping_periods'][] = $period->id;
            }

            $previous = $period;
        }
    }
}
