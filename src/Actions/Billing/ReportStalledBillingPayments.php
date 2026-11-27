<?php

namespace Midariadev\Multitenant\Actions\Billing;

use Midariadev\Multitenant\Billing\Enums\PaymentStatus;
use Midariadev\Multitenant\Billing\Exceptions\BillingException;
use Midariadev\Multitenant\Models\BillingPayment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Says out loud what a reconciliation run cannot fix on its own. It only
 * reads and reports: it never changes a payment, activates a subscription or
 * decides that money was or was not taken.
 *
 * Three things are reported to the error tracker, each once rather than on
 * every fifteen-minute run:
 *
 * - a pending payment without a provider id that crossed the window for
 *   searching by reference: nothing will ask about it again. Usually a
 *   checkout nobody paid; it is only said that it stopped being followed,
 *   not that it was charged. Each one once, as it crosses the line;
 * - a pending payment the provider knows about (it has a provider id) still
 *   unresolved after `alert_pending_after_hours`: the reconciliation keeps
 *   asking, but somebody should look. Each one again every
 *   `alert_repeat_after_hours` while it lasts;
 * - runs that keep failing (`alert_after_failing_runs` in a row with
 *   errors): the reconciliation is not recovering anything. A run without
 *   errors ends the streak, so a new streak is reported again.
 *
 * A decline or any other answer the provider gave is not an error here: only
 * not getting an answer, or getting one that cannot be applied, is.
 */
class ReportStalledBillingPayments
{
    /** How far back a payment that crossed the search window is still news. */
    private const UNFOLLOWABLE_LOOKBACK_DAYS = 7;

    /** References listed in one alert; the count says how many there are in all. */
    private const LISTED = 10;

    private const FAILING_RUNS = 'billing:reconcile:failing-runs';

    private const FAILING_RUNS_ALERTED = 'billing:reconcile:failing-runs-alerted';

    /**
     * @return bool whether the reconciliation itself needs attention (it keeps failing)
     */
    public function handle(PendingReconciliationReport $report): bool
    {
        $this->reportUnfollowable($report);
        $this->reportLongPending($report);

        return $this->reportFailingRuns($report);
    }

    private function reportUnfollowable(PendingReconciliationReport $report): void
    {
        $searchedSince = now()->subHours($this->hours('search_by_reference_for_hours', 72));

        $payments = BillingPayment::query()
            ->where('status', PaymentStatus::Pending)
            ->whereNull('provider_payment_id')
            ->where('created_at', '<', $searchedSince)
            ->where('created_at', '>=', $searchedSince->copy()->subDays(self::UNFOLLOWABLE_LOOKBACK_DAYS))
            ->orderBy('created_at')
            ->get(['id', 'reference', 'provider', 'created_at']);

        // Claimed for longer than a payment stays in the lookback, so each
        // one is reported once.
        $new = $this->claimEach($payments, 'unfollowable', now()->addDays(self::UNFOLLOWABLE_LOOKBACK_DAYS + 1));

        if ($new->isEmpty()) {
            return;
        }

        $this->alert(
            $report,
            "{$new->count()} pending billing payment(s) without a provider payment id are no longer reconciled automatically",
            'They will settle only if their webhook still arrives. This does not mean they were charged; check them at the provider.',
            $new,
        );
    }

    private function reportLongPending(PendingReconciliationReport $report): void
    {
        $payments = BillingPayment::query()
            ->where('status', PaymentStatus::Pending)
            ->whereNotNull('provider_payment_id')
            ->where('created_at', '<', now()->subHours($this->hours('alert_pending_after_hours', 24)))
            ->orderBy('created_at')
            ->get(['id', 'reference', 'provider', 'created_at']);

        $new = $this->claimEach($payments, 'long-pending', now()->addHours($this->hours('alert_repeat_after_hours', 24)));

        if ($new->isEmpty()) {
            return;
        }

        $this->alert(
            $report,
            "{$new->count()} billing payment(s) the provider knows about are still pending after {$this->hours('alert_pending_after_hours', 24)} hours",
            'The reconciliation keeps asking about them; check them at the provider.',
            $new,
        );
    }

    /**
     * A streak of runs with errors, counted across runs. Runs never overlap
     * (`withoutOverlapping()`, `onOneServer()`), so the counter is only ever
     * moved by one of them.
     */
    private function reportFailingRuns(PendingReconciliationReport $report): bool
    {
        if ($report->errors === 0) {
            Cache::forget(self::FAILING_RUNS);
            Cache::forget(self::FAILING_RUNS_ALERTED);

            return false;
        }

        // `add` first: some stores do not increment a key that is not there.
        Cache::add(self::FAILING_RUNS, 0, now()->addDay());
        $streak = (int) Cache::increment(self::FAILING_RUNS);
        $threshold = max(1, (int) config('multitenant-billing.pending_reconciliation.alert_after_failing_runs', 4));

        if ($streak < $threshold) {
            return false;
        }

        if (Cache::add(self::FAILING_RUNS_ALERTED, true, now()->addHours($this->hours('alert_repeat_after_hours', 24)))) {
            Log::warning('The billing reconciliation keeps failing.', [
                'reconciliation_run' => $report->run,
                'failing_runs' => $streak,
                'errors' => $report->errors,
                'queried' => $report->queried,
            ]);

            report(new BillingException("The billing reconciliation failed for {$streak} runs in a row ({$report->errors} of {$report->queried} payments in the last one); pending payments are not being recovered. See the reconciliation log."));
        }

        return true;
    }

    /**
     * The payments not reported yet, each claimed atomically so two runs —
     * or a run and its retry — never report the same one twice.
     *
     * @param  Collection<int, BillingPayment>  $payments
     * @return Collection<int, BillingPayment>
     */
    private function claimEach(Collection $payments, string $condition, \DateTimeInterface $until): Collection
    {
        return $payments->filter(fn (BillingPayment $payment): bool => Cache::add("billing:alert:{$condition}:{$payment->id}", true, $until))->values();
    }

    /**
     * Ids and references only: never the customer or the provider's metadata.
     *
     * @param  Collection<int, BillingPayment>  $payments
     */
    private function alert(PendingReconciliationReport $report, string $summary, string $advice, Collection $payments): void
    {
        $listed = $payments->take(self::LISTED);

        Log::warning("{$summary}.", [
            'reconciliation_run' => $report->run,
            'count' => $payments->count(),
            'payments' => $payments->map(fn (BillingPayment $payment): array => [
                'payment_id' => $payment->id,
                'reference' => $payment->reference,
                'provider' => $payment->provider,
                'opened_at' => $payment->created_at?->toIso8601String(),
            ])->all(),
        ]);

        $more = $payments->count() > self::LISTED ? ' and '.($payments->count() - self::LISTED).' more' : '';

        report(new BillingException("{$summary}: {$listed->pluck('reference')->implode(', ')}{$more}. {$advice}"));
    }

    private function hours(string $key, int $default): int
    {
        return max(1, (int) config("multitenant-billing.pending_reconciliation.{$key}", $default));
    }
}
