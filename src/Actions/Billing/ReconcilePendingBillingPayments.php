<?php

namespace Midariadev\Multitenant\Actions\Billing;

use Midariadev\Multitenant\Billing\Enums\PaymentStatus;
use Midariadev\Multitenant\Billing\Exceptions\BillingException;
use Midariadev\Multitenant\Models\BillingPayment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * A safety net under the webhook, never a replacement for it.
 *
 * The provider's webhook settles a payment within seconds. When one is lost
 * or late, or the provider was briefly unreachable, a payment can stay
 * Pending; this asks the provider about it again through
 * `ConbusinessBillingPaymentWithProvider`, which checks the answer is about this
 * payment and feeds it to `SettleBillingPayment` — the same transaction, row
 * lock and `becameApproved()` gate as the webhook, so the two can race freely
 * and a subscription is still activated once. Nothing here decides a
 * transition, checks an amount or activates anything on its own.
 *
 * - A payment whose provider id is known is asked about by that id
 *   (`getPayment()`). One whose id never arrived — the webhook that would
 *   have brought it was lost — is searched for by the application's reference
 *   (`findPaymentByReference()`), which is unique per attempt. Whatever the
 *   provider finds, its id is stored, so the next run asks by id.
 * - A reference the provider does not know is left Pending. It is searched
 *   for again on later runs only while the payment is younger than
 *   `pending_reconciliation.search_by_reference_for_hours`; past that, a
 *   checkout nobody paid stops costing a request on every run.
 * - Only Pending payments are read, never a final one: a VOIDED arriving
 *   after an APPROVED stays subject to `PaymentStatus::canTransitionTo()`,
 *   which keeps the approval; reversing payments is not part of billing yet.
 * - A payment is left alone until it is `pending_reconciliation.after_minutes`
 *   old: the customer may still be on the checkout.
 * - One payment failing — the provider down, a timeout, a report that does not
 *   match — is logged and the run goes on. A programming error is not caught.
 */
class ReconcilePendingBillingPayments
{
    public function __construct(private ConbusinessBillingPaymentWithProvider $conbusinessBillingPaymentWithProvider) {}

    public function handle(?int $limit = null): PendingReconciliationReport
    {
        $report = new PendingReconciliationReport;
        $limit = max(0, $limit ?? (int) config('multitenant-billing.pending_reconciliation.limit', 200));
        $batchSize = max(1, (int) config('multitenant-billing.pending_reconciliation.batch_size', 50));

        $report->found = $this->candidates()->count();
        $report->withoutProviderPaymentId = $this->candidates()->whereNull('provider_payment_id')->count();
        $report->tooOldToSearch = $this->due()
            ->whereNull('provider_payment_id')
            ->where('created_at', '<', $this->searchByReferenceSince())
            ->count();

        if ($report->tooOldToSearch > 0) {
            Log::info('Pending billing payments without a provider payment id are too old to search for.', [
                'reconciliation_run' => $report->run,
                'count' => $report->tooOldToSearch,
            ]);
        }

        $this->candidates()
            ->lazyById($batchSize)
            ->take($limit)
            ->each(fn (BillingPayment $payment) => $this->reconcile($payment, $report));

        return $report;
    }

    /**
     * Pending payments old enough to ask about.
     *
     * @return Builder<BillingPayment>
     */
    private function due(): Builder
    {
        $minutes = max(0, (int) config('multitenant-billing.pending_reconciliation.after_minutes', 30));

        return BillingPayment::query()
            ->where('status', PaymentStatus::Pending)
            ->where('created_at', '<=', now()->subMinutes($minutes));
    }

    /**
     * The ones this run may ask about: by provider id whenever there is one,
     * by reference only within the search window.
     *
     * @return Builder<BillingPayment>
     */
    private function candidates(): Builder
    {
        return $this->due()->where(fn (Builder $query) => $query
            ->whereNotNull('provider_payment_id')
            ->orWhere('created_at', '>=', $this->searchByReferenceSince()));
    }

    private function searchByReferenceSince(): \DateTimeInterface
    {
        return now()->subHours(max(0, (int) config('multitenant-billing.pending_reconciliation.search_by_reference_for_hours', 72)));
    }

    private function reconcile(BillingPayment $payment, PendingReconciliationReport $report): void
    {
        $byReference = $payment->provider_payment_id === null;

        try {
            $update = $byReference
                ? $this->conbusinessBillingPaymentWithProvider->handleByReference($payment)
                : $this->conbusinessBillingPaymentWithProvider->handle($payment, (string) $payment->provider_payment_id);
        } catch (InvalidArgumentException $exception) {
            // A provider that is not configured is the application's problem, not the
            // payment's: reported so it is seen, and the run goes on.
            $report->errors++;
            report($exception);

            return;
        } catch (BillingException $exception) {
            $report->queried++;
            $report->errors++;
            $this->logFailure($payment, $exception, $report);

            return;
        }

        $report->queried++;

        if ($update === null) {
            $report->notFoundByReference++;

            Log::info('A pending billing payment has no transaction at its provider yet.', $this->safeContext($payment, $report));

            return;
        }

        if ($byReference) {
            $report->foundByReference++;

            Log::info('A pending billing payment was found at its provider by reference.', [
                ...$this->safeContext($payment, $report),
                'provider_payment_id' => $update->payment->provider_payment_id,
                'status' => $update->payment->status->value,
            ]);
        }

        if ($update->transitioned) {
            $report->recordTransition($update->payment->status);
        } else {
            $report->unchanged++;
        }
    }

    private function logFailure(BillingPayment $payment, Throwable $exception, PendingReconciliationReport $report): void
    {
        $details = method_exists($exception, 'context') ? (array) $exception->context() : [];

        Log::warning('A pending billing payment could not be reconciled.', [
            ...$details,
            ...$this->safeContext($payment, $report),
            'provider_payment_id' => $payment->provider_payment_id,
            'error' => $exception::class,
            'reason' => $exception->getMessage(),
        ]);
    }

    /**
     * What a log line may say about a payment: ids, never the customer or
     * the provider's metadata.
     *
     * @return array<string, string>
     */
    private function safeContext(BillingPayment $payment, PendingReconciliationReport $report): array
    {
        return [
            'reconciliation_run' => $report->run,
            'payment_id' => $payment->id,
            'reference' => $payment->reference,
            'provider' => $payment->provider,
        ];
    }
}
