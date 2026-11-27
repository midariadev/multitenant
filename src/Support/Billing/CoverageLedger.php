<?php

namespace Midariadev\Multitenant\Support\Billing;

use Midariadev\Multitenant\Enums\SubscriptionCoverageSource;
use Midariadev\Multitenant\Enums\SubscriptionStatus;
use Midariadev\Multitenant\Models\SubscriptionCoverage;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Reads money and AI cost against the time a subscription was granted
 * (`SubscriptionCoverage`). Read only.
 *
 * Revenue: the total is the applied payments, once each. Spread over time it
 * is a management figure — each paid coverage's amount in proportion to how
 * much of it a window overlaps — and not revenue recognition for accounting
 * or tax. It is read from the coverages' copy of each payment's amount, never
 * added to the payments themselves.
 *
 */
class CoverageLedger
{
    /**
     * @return Collection<int, SubscriptionCoverage>
     */
    public function coveragesOf(string $subscriptionId): Collection
    {
        return SubscriptionCoverage::query()
            ->where('subscription_id', $subscriptionId)
            ->orderBy('covers_from')
            ->orderBy('id')
            ->get();
    }

    /**
     * The coverages a moment falls in — one, unless the history is broken.
     *
     * @param  Collection<int, SubscriptionCoverage>  $coverages
     * @return list<SubscriptionCoverage>
     */
    public function coveragesAt(Collection $coverages, CarbonInterface $moment, ?SubscriptionStatus $reservedAs = null): array
    {
        $matches = $coverages->filter(fn (SubscriptionCoverage $coverage): bool => $coverage->covers_from->lessThanOrEqualTo($moment)
            && ($moment->lessThan($coverage->end())
                || ($coverage->ended_at !== null && $moment->equalTo($coverage->ended_at))))
            ->values();

        if ($matches->count() > 1 && $reservedAs !== null) {
            $matches = $matches->filter(fn (SubscriptionCoverage $coverage): bool => ($coverage->source === SubscriptionCoverageSource::Trial) === ($reservedAs === SubscriptionStatus::Trialing))->values();
        }

        return array_values($matches->all());
    }

    /**
     * What the paid coverages earned within `[$from, $until)`, per currency:
     * a management figure, spread in proportion to time and rounded down per
     * coverage, never an accounting one.
     *
     * @param  Collection<int, SubscriptionCoverage>  $coverages
     * @return array<string, int>
     */
    public function revenueWithin(Collection $coverages, CarbonInterface $from, CarbonInterface $until): array
    {
        $revenue = [];

        foreach ($coverages as $coverage) {
            if (! $coverage->isPaid() || $coverage->amount === null || $coverage->currency === null) {
                continue;
            }

            $length = $coverage->covers_from->diffInSeconds($coverage->end(), true);
            $start = $coverage->covers_from->max($from);
            $end = $coverage->end()->min($until);

            if ($length <= 0 || $end->lessThanOrEqualTo($start)) {
                continue;
            }

            $share = intdiv($coverage->amount * (int) $start->diffInSeconds($end, true), (int) $length);
            $revenue[$coverage->currency] = ($revenue[$coverage->currency] ?? 0) + $share;
        }

        return $revenue;
    }

}
