<?php

namespace Midariadev\Multitenant\Actions\Billing;

use Midariadev\Multitenant\Billing\BillingManager;
use Midariadev\Multitenant\Billing\Contracts\ReconcilesRefunds;
use Midariadev\Multitenant\Billing\Data\Currency;
use Midariadev\Multitenant\Billing\Data\ProviderDispute;
use Midariadev\Multitenant\Billing\Data\ProviderRefund;
use Midariadev\Multitenant\Billing\Data\RefundedTransaction;
use Midariadev\Multitenant\Billing\Enums\PaymentStatus;
use Midariadev\Multitenant\Billing\Enums\RefundRecordOutcome;
use Midariadev\Multitenant\Billing\Exceptions\BillingException;
use Midariadev\Multitenant\Models\BillingAlert;
use Midariadev\Multitenant\Models\BillingPayment;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * A safety net under the refund webhooks, never a replacement for them: asks
 * each provider that can give money back (`ReconcilesRefunds`) about refunds
 * and disputes the application may not have heard of, and records what is missing
 * through the same `RecordBillingPaymentRefund` as the webhook — the same row
 * lock, the same "only ever a larger amount", the same alert raised in the
 * same transaction. The two can race freely: between them one refund is
 * recorded once and alerted once.
 *
 * It decides nothing about access. It never settles, activates or changes a
 * payment's status, `paid_at`, the subscription, its coverage, its periods or
 * its credits; it only adds to `metadata.refunds`, and only for Approved
 * payments (a Pending one is `billing:reconcile-pending`'s).
 *
 * Nothing is recorded on a partial or doubtful answer. An order's refunded
 * net and tax must each equal the sum of its succeeded refunds — Polar adds a
 * refund to its order only once it succeeds, and takes it off again if it
 * then fails — and every refund must be in the order's currency, and the
 * order in the payment's; otherwise nothing is written and the difference is
 * alerted, once per amounts seen. Less refunded than recorded is never taken
 * off the record: it is alerted, once per amount. A dispute is never money:
 * it is alerted once per status, and whatever it gives back arrives as a
 * refund of its own.
 *
 * Where to look keeps no cursor that could be lost or skip something:
 *
 * - every run reads the refunds created in the last `window_days`, newest
 *   first, until one is older than the window or the list ends — an order
 *   that could not be read is read again by the next run, as long as its
 *   refund is in the window;
 * - every run also re-reads one in twenty-four of the Approved payments of
 *   the last `sweep_days` (by a stable hash of their id against the hour),
 *   so each one is checked once a day — refunds older than the window, and
 *   refunds reverted after it, included;
 * - every run reads all disputes; one already alerted in its status costs no
 *   further request.
 *
 * The cache only spares requests (an order whose listed refunds have not
 * changed since it was found in sync is not asked about again); losing it
 * costs requests, never a refund. A run makes at most `max_requests`, stops
 * at a refused credential (alerted at once) or a rate limit, and a run that
 * could not read everything says so; `alert_after_failing_runs` of those in a
 * row are alerted once per streak. An order that stays unreadable for
 * `alert_unreadable_after_hours` is alerted once a day.
 *
 * A dry run asks the same questions and writes nothing: no refund, no alert,
 * nothing in the cache.
 */
class ReconcileBillingPaymentRefunds
{
    private const SWEEP_PARTS = 24;

    private int $errorsInARow = 0;

    public function __construct(
        private BillingManager $billing,
        private RecordBillingPaymentRefund $recordBillingPaymentRefund,
        private RaiseBillingAlert $raiseBillingAlert,
    ) {}

    /**
     * @param  string|null  $transactionId  Only this order of the provider (with `$provider`), and its disputes.
     * @return list<RefundReconciliationReport> One per provider asked.
     */
    public function handle(bool $dryRun = false, ?string $provider = null, ?string $transactionId = null): array
    {
        if ($transactionId !== null && $provider === null) {
            throw new InvalidArgumentException('A single order is reconciled for one provider: name it.');
        }

        $reports = [];

        foreach ($this->providers($provider) as $name => $driver) {
            $reports[] = $this->reconcile($name, $driver, $dryRun, $transactionId);
        }

        return $reports;
    }

    /**
     * The configured providers that can give money back, are set up here and
     * have payments to reconcile. Any other provider costs nothing.
     *
     * @return array<string, ReconcilesRefunds>
     */
    private function providers(?string $only): array
    {
        $drivers = config('multitenant-billing.drivers');
        $providers = [];

        foreach (is_array($drivers) ? $drivers : [] as $name => $settings) {
            $class = is_array($settings) ? ($settings['class'] ?? null) : null;

            if (! is_string($name) || ($only !== null && $name !== $only) || ! is_string($class) || ! is_subclass_of($class, ReconcilesRefunds::class)) {
                continue;
            }

            $driver = $this->billing->driver($name);

            if (! $driver instanceof ReconcilesRefunds || ! $driver->canReconcileRefunds()) {
                continue;
            }

            if (! BillingPayment::query()->where('provider', $name)->exists()) {
                continue;
            }

            $providers[$name] = $driver;
        }

        return $providers;
    }

    private function reconcile(string $provider, ReconcilesRefunds $driver, bool $dryRun, ?string $transactionId): RefundReconciliationReport
    {
        $report = new RefundReconciliationReport($provider, $dryRun);
        $this->errorsInARow = 0;

        try {
            if ($transactionId !== null) {
                $report->windowComplete = true;
                $this->checkTransaction($driver, $report, $transactionId, null, swept: false, verify: true);
                $this->checkDisputes($driver, $report, $this->listDisputes($driver, $report), only: $transactionId);
            } else {
                $windowed = $this->listWindow($driver, $report);
                $disputes = $this->listDisputes($driver, $report);

                foreach ($windowed as $order => $refunds) {
                    $this->checkTransaction($driver, $report, $order, $refunds, swept: false);
                }

                $this->checkDisputes($driver, $report, $disputes);
                $this->sweep($driver, $report, array_keys($windowed));
            }
        } catch (RefundReconciliationStopped $stopped) {
            $report->stopped = $stopped->reason;
        }

        // A run where something failed says so above the routine line, and
        // the command exits with an error for it (`hasFailed()`).
        Log::log($report->hasFailed() ? 'warning' : 'info', 'Billing refunds reconciled.', ['reconciliation_run' => $report->run, ...$report->toArray()]);

        if (! $dryRun) {
            $this->followUp($report);
        }

        return $report;
    }

    /**
     * The refunds created in the window, grouped by order, newest first.
     *
     * @return array<string, list<ProviderRefund>>
     */
    private function listWindow(ReconcilesRefunds $driver, RefundReconciliationReport $report): array
    {
        $since = now()->subDays($this->setting('window_days', 7));
        $perPage = $this->setting('page_size', 100);
        $byOrder = [];
        $seen = [];
        $previous = null;
        $page = 1;

        try {
            while (true) {
                $result = $this->ask($driver, $report, fn () => $driver->refundsPage($page, $perPage));

                foreach ($result->refunds as $refund) {
                    if ($previous !== null && $refund->createdAt->greaterThan($previous)) {
                        // The list moved under the run in a way "newest
                        // first" cannot explain: not read as complete.
                        $report->errors++;
                        $this->listFailed($report, 'refunds', 'Refunds were not listed newest first.');

                        return $byOrder;
                    }

                    $previous = $refund->createdAt;

                    if ($refund->createdAt->lessThan($since)) {
                        $report->windowComplete = true;

                        return $byOrder;
                    }

                    if (isset($seen[$refund->id])) {
                        // A refund created while paging pushes the rest one
                        // place down: read twice, never skipped.
                        continue;
                    }

                    $seen[$refund->id] = true;
                    $byOrder[$refund->transactionId][] = $refund;
                    $report->refundsListed++;
                }

                if (! $result->hasMore()) {
                    $report->windowComplete = true;

                    return $byOrder;
                }

                $page++;
            }
        } catch (BillingException $exception) {
            $this->listFailed($report, 'refunds', $exception);

            return $byOrder;
        }
    }

    /**
     * Every dispute the provider has, page by page.
     *
     * @return list<ProviderDispute>
     */
    private function listDisputes(ReconcilesRefunds $driver, RefundReconciliationReport $report): array
    {
        $disputes = [];
        $page = 1;

        try {
            while (true) {
                $result = $this->ask($driver, $report, fn () => $driver->disputesPage($page, $this->setting('page_size', 100)));
                array_push($disputes, ...$result->disputes);
                $report->disputesListed += count($result->disputes);

                if (! $result->hasMore()) {
                    $report->disputesComplete = true;

                    return $disputes;
                }

                $page++;
            }
        } catch (BillingException $exception) {
            $this->listFailed($report, 'disputes', $exception);

            return $disputes;
        }
    }

    /**
     * One order: what the provider says was given back, against its refunds
     * and against the application's record.
     *
     * @param  list<ProviderRefund>|null  $listed  Its refunds as the window listed them, to skip an order unchanged since it was found in sync.
     * @param  bool  $verify  Check the order against its refunds even when it already agrees with the application's record (one order asked about by name).
     */
    private function checkTransaction(ReconcilesRefunds $driver, RefundReconciliationReport $report, string $transactionId, ?array $listed, bool $swept, bool $verify = false): void
    {
        $fingerprint = $listed === null ? null : $this->fingerprint($report->provider, $transactionId, $listed);

        if ($fingerprint !== null && Cache::has($fingerprint)) {
            $report->inSync++;

            return;
        }

        $report->checked++;
        $report->swept += $swept ? 1 : 0;

        try {
            $order = $this->ask($driver, $report, fn () => $driver->refundedTransaction($transactionId));
        } catch (BillingException $exception) {
            $this->unreadable($report, $transactionId, $exception);

            return;
        }

        $payment = $order->reference === null ? null : BillingPayment::query()
            ->where('reference', $order->reference)
            ->where('provider', $report->provider)
            ->first();

        if ($payment === null) {
            $report->foreign++;
            $this->line($report, $order, null, null, 'foreign');

            return;
        }

        if ($payment->status !== PaymentStatus::Approved) {
            $report->notApproved++;
            $this->line($report, $order, $payment, null, 'not_approved');

            return;
        }

        $recordedMinor = $this->recordedMinor($payment, $transactionId);

        if (! $verify && ($recordedMinor ?? 0) === $order->totalRefundedMinor() && Currency::normalize($payment->currency) === $order->currency) {
            $this->inSync($report, $order, $payment, $fingerprint);

            return;
        }

        try {
            $refunds = $this->ask($driver, $report, fn () => $driver->refundsOfTransaction($transactionId));
        } catch (BillingException $exception) {
            $this->unreadable($report, $transactionId, $exception);

            return;
        }

        $this->forgetUnreadable($report, $transactionId);

        if (! $this->addsUp($order, $refunds)) {
            $report->inconsistent++;
            $this->line($report, $order, $payment, $refunds, 'inconsistent');
            $this->raiseInconsistent($report, $order, $payment, $refunds);

            return;
        }

        $this->apply($report, $order, $payment, $refunds, $fingerprint);
    }

    /**
     * Record what the provider says through the webhook's own action — or,
     * in a dry run, say what it would do.
     *
     * @param  list<ProviderRefund>  $refunds
     */
    private function apply(RefundReconciliationReport $report, RefundedTransaction $order, BillingPayment $payment, array $refunds, ?string $fingerprint): void
    {
        $total = $order->totalRefundedMinor();

        if ($report->dryRun) {
            $outcome = $this->predict($payment, $order);
        } elseif ($total === 0) {
            $outcome = $this->recordBillingPaymentRefund->handleNothingRefunded($report->provider, $payment->reference, $order->transactionId, $order->currency, 'reconciliation');
        } else {
            $disputed = collect($refunds)->first(fn (ProviderRefund $refund): bool => $refund->succeeded() && $refund->disputeId !== null);

            $outcome = $this->recordBillingPaymentRefund->handle(
                $report->provider,
                $payment->reference,
                $order->transactionId,
                refundedMinor: $total,
                refunded: $this->wholeUnits($total),
                currency: $order->currency,
                source: 'reconciliation',
                disputeId: $disputed?->disputeId,
                current: true,
            );
        }

        match ($outcome) {
            RefundRecordOutcome::Recorded => $report->recorded++,
            RefundRecordOutcome::ReportedLower => $report->reportedLower++,
            RefundRecordOutcome::CurrencyMismatch => $report->currencyMismatches++,
            RefundRecordOutcome::NoSuchPayment => $report->foreign++,
            RefundRecordOutcome::AlreadyRecorded, RefundRecordOutcome::OlderReport => $report->inSync++,
        };

        if (in_array($outcome, [RefundRecordOutcome::Recorded, RefundRecordOutcome::AlreadyRecorded], true)) {
            // the application's record now says what the provider does.
            $this->inSync($report, $order, $payment, $fingerprint, count: false);
        }

        $this->line($report, $order, $payment, $refunds, ($report->dryRun ? 'would_' : '').$outcome->value);
    }

    /**
     * What `RecordBillingPaymentRefund` would answer, read without its lock:
     * a dry run only says it, a run does it.
     */
    private function predict(BillingPayment $payment, RefundedTransaction $order): RefundRecordOutcome
    {
        $total = $order->totalRefundedMinor();

        if (Currency::normalize($payment->currency) !== $order->currency && $total > 0) {
            return RefundRecordOutcome::CurrencyMismatch;
        }

        $entry = $payment->metadata['refunds'][$order->transactionId] ?? null;
        $entry = is_array($entry) ? $entry : [];

        // The same comparison as the action: exactly on the minor units, by
        // whole units for an entry that only has those.
        [$recorded, $reported] = is_int($entry['amount_minor'] ?? null)
            ? [$entry['amount_minor'], $total]
            : [is_int($entry['amount'] ?? null) ? $entry['amount'] : null, $this->wholeUnits($total)];

        return match (true) {
            $recorded === null => $total > 0 ? RefundRecordOutcome::Recorded : RefundRecordOutcome::AlreadyRecorded,
            $reported < $recorded => RefundRecordOutcome::ReportedLower,
            $total > 0 && $reported > $recorded => RefundRecordOutcome::Recorded,
            default => RefundRecordOutcome::AlreadyRecorded,
        };
    }

    private function inSync(RefundReconciliationReport $report, RefundedTransaction $order, BillingPayment $payment, ?string $fingerprint, bool $count = true): void
    {
        if ($count) {
            $report->inSync++;
            $this->line($report, $order, $payment, null, 'in_sync');
        }

        if ($report->dryRun) {
            return;
        }

        $this->forgetUnreadable($report, $order->transactionId);

        if ($fingerprint !== null) {
            Cache::put($fingerprint, true, now()->addDays($this->setting('window_days', 7) + 1));
        }
    }

    /**
     * Each new status of a dispute about one of the application's payments is told
     * once. A dispute already told in its status costs no request; one about
     * an order the application never opened is another environment's.
     *
     * @param  list<ProviderDispute>  $disputes
     */
    private function checkDisputes(ReconcilesRefunds $driver, RefundReconciliationReport $report, array $disputes, ?string $only = null): void
    {
        foreach ($disputes as $dispute) {
            if ($only !== null && $dispute->transactionId !== $only) {
                continue;
            }

            $occurrence = "dispute|{$report->provider}|{$dispute->id}|{$dispute->status}";
            $foreign = 'billing:refunds:foreign-dispute:'.BillingAlert::keyFor($occurrence);

            if (! $report->dryRun && (Cache::has($foreign) || BillingAlert::query()->where('idempotency_key', BillingAlert::keyFor($occurrence))->exists())) {
                continue;
            }

            $payment = BillingPayment::query()
                ->where('provider', $report->provider)
                ->where('provider_payment_id', $dispute->transactionId)
                ->first();

            if ($payment === null) {
                try {
                    $order = $this->ask($driver, $report, fn () => $driver->refundedTransaction($dispute->transactionId));
                } catch (BillingException $exception) {
                    $this->unreadable($report, $dispute->transactionId, $exception);

                    continue;
                }

                $payment = $order->reference === null ? null : BillingPayment::query()
                    ->where('reference', $order->reference)
                    ->where('provider', $report->provider)
                    ->first();
            }

            if ($payment === null) {
                if (! $report->dryRun) {
                    Cache::put($foreign, true, now()->addDays($this->setting('sweep_days', 90)));
                }

                continue;
            }

            $report->disputesAlerted++;
            $report->lines[] = [
                'order' => $dispute->transactionId,
                'reference' => $payment->reference,
                'dispute' => $dispute->id,
                'dispute_status' => $dispute->status,
                'decision' => $report->dryRun ? 'would_alert_dispute' : 'alerted_dispute',
            ];

            if ($report->dryRun) {
                continue;
            }

            $label = ucfirst($report->provider);
            $amount = $dispute->amountMinor === null ? '' : " for {$dispute->amountMinor} minor units".($dispute->currency === null ? '' : " of {$dispute->currency}");

            $this->raiseBillingAlert->handle(
                kind: 'dispute',
                occurrence: $occurrence,
                summary: "{$label} has a dispute on an order of a billing payment; nothing was recorded or revoked.",
                message: "{$label} reports dispute [{$dispute->id}]{$amount}, now [{$dispute->status}], on order [{$dispute->transactionId}] of billing payment [{$payment->reference}]. A dispute is not a refund: nothing was recorded and the business keeps its access. Any money it gives back arrives as a refund and is recorded as one; follow it at {$label}.",
                context: [
                    'provider' => $report->provider,
                    'payment_id' => $payment->id,
                    'reference' => $payment->reference,
                    'order_id' => $dispute->transactionId,
                    'dispute_id' => $dispute->id,
                    'dispute_status' => $dispute->status,
                    'dispute_amount_minor' => $dispute->amountMinor,
                    'currency' => $dispute->currency,
                ],
                provider: $report->provider,
                billingPaymentId: $payment->id,
            );
        }
    }

    /**
     * This hour's share of the Approved payments of the sweep window: every
     * order each one knows of — the one it was paid with, and any other it
     * has a refund recorded for — that the window did not already read.
     *
     * @param  list<string>  $alreadyRead
     */
    private function sweep(ReconcilesRefunds $driver, RefundReconciliationReport $report, array $alreadyRead): void
    {
        $part = (int) now()->format('G') % self::SWEEP_PARTS;
        $read = array_fill_keys($alreadyRead, true);

        BillingPayment::query()
            ->where('provider', $report->provider)
            ->where('status', PaymentStatus::Approved)
            ->where('paid_at', '>=', now()->subDays($this->setting('sweep_days', 90)))
            ->orderBy('id')
            ->get(['id', 'provider_payment_id', 'metadata'])
            ->filter(fn (BillingPayment $payment): bool => crc32($payment->id) % self::SWEEP_PARTS === $part)
            ->each(function (BillingPayment $payment) use ($driver, $report, &$read): void {
                $refunds = $payment->metadata['refunds'] ?? null;
                $orders = array_filter([$payment->provider_payment_id, ...(is_array($refunds) ? array_keys($refunds) : [])], fn (mixed $order): bool => is_string($order) && $order !== '');

                foreach (array_unique($orders) as $order) {
                    if (isset($read[$order])) {
                        continue;
                    }

                    $read[$order] = true;
                    $this->checkTransaction($driver, $report, $order, null, swept: true);
                }
            });
    }

    /**
     * Ask the provider once, within the run's budget, and stop the run when
     * asking again cannot help.
     *
     * @template TAnswer
     *
     * @param  Closure(): TAnswer  $question
     * @return TAnswer
     */
    private function ask(ReconcilesRefunds $driver, RefundReconciliationReport $report, Closure $question): mixed
    {
        if ($report->requests >= $this->setting('max_requests', 60)) {
            throw new RefundReconciliationStopped('requests');
        }

        $report->requests++;

        try {
            $answer = $question();
        } catch (BillingException $exception) {
            $report->errors++;

            if ($driver->isUnauthorized($exception)) {
                $this->raiseUnauthorized($report, $exception);

                throw new RefundReconciliationStopped('unauthorized');
            }

            if ($driver->isRateLimited($exception)) {
                $report->retryAfter = $driver->retryAfterSeconds($exception);

                throw new RefundReconciliationStopped('rate_limited');
            }

            if (++$this->errorsInARow >= $this->setting('max_errors_in_a_row', 3)) {
                throw new RefundReconciliationStopped('errors');
            }

            throw $exception;
        }

        $this->errorsInARow = 0;

        return $answer;
    }

    /**
     * The order's refunded net and tax are, each exactly, the sums of its
     * succeeded refunds, and every refund is in the order's currency.
     *
     * @param  list<ProviderRefund>  $refunds
     */
    private function addsUp(RefundedTransaction $order, array $refunds): bool
    {
        $net = 0;
        $tax = 0;

        foreach ($refunds as $refund) {
            if ($refund->currency !== $order->currency || $refund->transactionId !== $order->transactionId) {
                return false;
            }

            if ($refund->succeeded()) {
                $net += $refund->amountMinor;
                $tax += $refund->taxMinor;
            }
        }

        return $net === $order->refundedMinor && $tax === $order->refundedTaxMinor;
    }

    /**
     * @param  list<ProviderRefund>  $refunds
     */
    private function raiseInconsistent(RefundReconciliationReport $report, RefundedTransaction $order, BillingPayment $payment, array $refunds): void
    {
        if ($report->dryRun) {
            return;
        }

        $succeeded = collect($refunds)->filter(fn (ProviderRefund $refund): bool => $refund->succeeded());
        $net = (int) $succeeded->sum('amountMinor');
        $tax = (int) $succeeded->sum('taxMinor');
        $currencies = collect($refunds)->pluck('currency')->unique()->sort()->implode(',');
        $label = ucfirst($report->provider);

        $this->raiseBillingAlert->handle(
            kind: 'refund_inconsistent',
            occurrence: "refund_inconsistent|{$report->provider}|{$order->transactionId}|{$order->refundedMinor}|{$order->refundedTaxMinor}|{$order->currency}|{$net}|{$tax}|{$currencies}",
            summary: "{$label} reports refunds that do not add up to what its order says; nothing was recorded.",
            message: "{$label} order [{$order->transactionId}] of billing payment [{$payment->reference}] says {$order->refundedMinor} refunded plus {$order->refundedTaxMinor} of tax in {$order->currency}, but its succeeded refunds add up to {$net} plus {$tax} of tax ({$currencies}). Nothing was recorded and the business keeps its access; check the order at {$label}.",
            context: [
                'provider' => $report->provider,
                'payment_id' => $payment->id,
                'reference' => $payment->reference,
                'order_id' => $order->transactionId,
                'order_refunded_minor' => $order->refundedMinor,
                'order_refunded_tax_minor' => $order->refundedTaxMinor,
                'refunds_net_minor' => $net,
                'refunds_tax_minor' => $tax,
                'currency' => $order->currency,
                'refunds' => count($refunds),
            ],
            provider: $report->provider,
            billingPaymentId: $payment->id,
        );
    }

    private function raiseUnauthorized(RefundReconciliationReport $report, BillingException $exception): void
    {
        if ($report->dryRun) {
            return;
        }

        $label = ucfirst($report->provider);

        $this->raiseBillingAlert->handle(
            kind: 'refund_reconciliation_unauthorized',
            occurrence: "refund_reconciliation_unauthorized|{$report->provider}|".now()->toDateString(),
            summary: "{$label} refused the credentials of the refund reconciliation.",
            message: "{$label} refused the application's credentials while reconciling refunds ({$exception->getMessage()}). Refunds and disputes whose webhook was lost are not being recovered until the token is fixed; it needs to read orders, refunds and disputes.",
            context: ['provider' => $report->provider, 'reconciliation_run' => $report->run],
            provider: $report->provider,
        );
    }

    /**
     * An order the provider could not be asked about, or answered unusably:
     * read again by the next run while it is in the window or the sweep, and
     * alerted once a day once it has been unreadable for long enough.
     */
    private function unreadable(RefundReconciliationReport $report, string $transactionId, BillingException $exception): void
    {
        $report->unreadable++;
        $report->lines[] = ['order' => $transactionId, 'decision' => 'unreadable', 'error' => $exception->getMessage()];

        Log::warning('A refund of a billing payment could not be reconciled.', [
            'reconciliation_run' => $report->run,
            'provider' => $report->provider,
            'order_id' => $transactionId,
            'error' => $exception::class,
            'reason' => $exception->getMessage(),
        ]);

        if ($report->dryRun) {
            return;
        }

        $key = $this->unreadableKey($report, $transactionId);
        Cache::add($key, now()->getTimestamp(), now()->addDays(3));
        $since = (int) Cache::get($key, now()->getTimestamp());

        if (now()->getTimestamp() - $since < $this->setting('alert_unreadable_after_hours', 24) * 3600) {
            return;
        }

        $label = ucfirst($report->provider);
        $payment = BillingPayment::query()->where('provider', $report->provider)->where('provider_payment_id', $transactionId)->first();

        $this->raiseBillingAlert->handle(
            kind: 'refund_order_unreadable',
            occurrence: "refund_order_unreadable|{$report->provider}|{$transactionId}|".now()->toDateString(),
            summary: "An order's refunds could not be reconciled for a day; it is still being asked about.",
            message: "{$label} order [{$transactionId}] could not be read while reconciling refunds since ".date(DATE_ATOM, $since)." ({$exception->getMessage()}). Its refunds may be missing from the application; check the order at {$label}.",
            context: ['provider' => $report->provider, 'order_id' => $transactionId, 'payment_id' => $payment?->id, 'reference' => $payment?->reference],
            provider: $report->provider,
            billingPaymentId: $payment?->id,
        );
    }

    /**
     * A list the run could not read to its end. The request already counts as
     * an error, and the next run reads the list again; this is what tells
     * why. A run stopped by its own budget is not a failure, and says nothing.
     */
    private function listFailed(RefundReconciliationReport $report, string $list, BillingException|string $reason): void
    {
        Log::warning("The {$list} of a provider could not be read to their end while reconciling refunds.", [
            'reconciliation_run' => $report->run,
            'provider' => $report->provider,
            'error' => $reason instanceof BillingException ? $reason::class : null,
            'reason' => $reason instanceof BillingException ? $reason->getMessage() : $reason,
        ]);
    }

    private function forgetUnreadable(RefundReconciliationReport $report, string $transactionId): void
    {
        if (! $report->dryRun) {
            Cache::forget($this->unreadableKey($report, $transactionId));
        }
    }

    /**
     * A streak of runs that could not read or resolve everything is told
     * once, however long it lasts; a complete run ends it.
     */
    private function followUp(RefundReconciliationReport $report): void
    {
        $streak = "billing:refunds:failing-runs:{$report->provider}";
        $started = "billing:refunds:failing-since:{$report->provider}";

        if (! $report->isIncomplete()) {
            Cache::forget($streak);
            Cache::forget($started);

            return;
        }

        Cache::add($streak, 0, now()->addDays(2));
        Cache::add($started, now()->getTimestamp(), now()->addDays(2));
        $runs = (int) Cache::increment($streak);

        if ($runs < $this->setting('alert_after_failing_runs', 3)) {
            return;
        }

        $label = ucfirst($report->provider);

        $this->raiseBillingAlert->handle(
            kind: 'refund_reconciliation_failing',
            occurrence: "refund_reconciliation_failing|{$report->provider}|".Cache::get($started),
            summary: 'The billing refund reconciliation keeps not finishing.',
            message: "The refund reconciliation with {$label} has not read or resolved everything for {$runs} runs in a row (last: ".($report->stopped ?? 'incomplete').", {$report->errors} errors, {$report->requests} requests). Refunds and disputes whose webhook was lost may be missing; see the reconciliation log.",
            context: ['provider' => $report->provider, 'reconciliation_run' => $report->run, 'failing_runs' => $runs, 'stopped' => $report->stopped],
            provider: $report->provider,
        );
    }

    /**
     * What the application recorded as given back of the order, in minor units, or
     * null when it recorded nothing — or only whole units, which an exact
     * amount cannot be compared with here.
     */
    private function recordedMinor(BillingPayment $payment, string $transactionId): ?int
    {
        $entry = $payment->metadata['refunds'][$transactionId] ?? null;

        if (! is_array($entry)) {
            return null;
        }

        return is_int($entry['amount_minor'] ?? null) ? $entry['amount_minor'] : -1;
    }

    /**
     * Whole units of the minor ones: every currency the application charges in has a
     * hundred.
     */
    private function wholeUnits(int $minor): int
    {
        return intdiv($minor, 100);
    }

    /**
     * @param  list<ProviderRefund>  $refunds
     */
    private function fingerprint(string $provider, string $transactionId, array $refunds): string
    {
        $parts = array_map(fn (ProviderRefund $refund): string => implode(':', [$refund->id, $refund->status->value, $refund->amountMinor, $refund->taxMinor, $refund->currency, $refund->modifiedAt?->toIso8601String()]), $refunds);
        sort($parts);

        return "billing:refunds:in-sync:{$provider}:{$transactionId}:".hash('sha256', implode('|', $parts));
    }

    private function unreadableKey(RefundReconciliationReport $report, string $transactionId): string
    {
        return "billing:refunds:unreadable:{$report->provider}:{$transactionId}";
    }

    /**
     * @param  list<ProviderRefund>|null  $refunds
     */
    private function line(RefundReconciliationReport $report, RefundedTransaction $order, ?BillingPayment $payment, ?array $refunds, string $decision): void
    {
        $succeeded = $refunds === null ? null : collect($refunds)->filter(fn (ProviderRefund $refund): bool => $refund->succeeded());

        $report->lines[] = [
            'order' => $order->transactionId,
            'reference' => $payment?->reference,
            'order_status' => $order->status,
            'currency' => $order->currency,
            'recorded_minor' => $payment === null ? null : $this->recordedMinor($payment, $order->transactionId),
            'order_refunded_minor' => $order->refundedMinor,
            'order_refunded_tax_minor' => $order->refundedTaxMinor,
            'refunds' => $refunds === null ? null : collect($refunds)->countBy(fn (ProviderRefund $refund): string => $refund->status->value)->map(fn (int $count, string $status): string => "{$status}:{$count}")->implode(','),
            'refunds_net_minor' => $succeeded === null ? null : (int) $succeeded->sum('amountMinor'),
            'refunds_tax_minor' => $succeeded === null ? null : (int) $succeeded->sum('taxMinor'),
            'decision' => $decision,
        ];
    }

    private function setting(string $key, int $default): int
    {
        return max(1, (int) config("multitenant-billing.refund_reconciliation.{$key}", $default));
    }
}
