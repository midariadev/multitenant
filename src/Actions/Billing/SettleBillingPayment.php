<?php

namespace Midariadev\Multitenant\Actions\Billing;

use Midariadev\Multitenant\Billing\Data\PaymentResponse;
use Midariadev\Multitenant\Billing\Enums\PaymentStatus;
use Midariadev\Multitenant\Billing\Exceptions\BillingException;
use Midariadev\Multitenant\Billing\Exceptions\BillingReportMismatch;
use Midariadev\Multitenant\Models\BillingPayment;
use Midariadev\Multitenant\Models\Subscription;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Applies a provider's verified report about a payment and, when that report
 * is the one that approves it, buys the period it paid for — in one
 * transaction, so a payment is never Approved without its consequence, nor
 * the other way round.
 *
 * Idempotency is `ApplyBillingPaymentUpdate`'s: it locks the payment row for
 * the whole transaction and answers `becameApproved()` for exactly one report,
 * so a duplicated or concurrent approval waits for the first, finds the
 * payment Approved and activates nothing.
 *
 * Two different payments for the same period — two checkouts opened before
 * either was paid — are decided on the subscription row, locked after the
 * payment's: only a payment opened after the subscription's last activation
 * buys a period. The other is still Approved, because the money was taken,
 * but it is never applied: it is left refund due and reported.
 */
class SettleBillingPayment
{
    /**
     * How long an alert about one unapplied approval silences the next: longer
     * than any provider keeps retrying an event.
     */
    private const UNAPPLIED_APPROVAL_ALERT_DAYS = 7;

    public function __construct(
        private ApplyBillingPaymentUpdate $applyBillingPaymentUpdate,
        private ActivateSubscription $activateSubscription,
    ) {}

    /**
     * @throws BillingException when the report does not match a payment the application opened; nothing changes.
     */
    public function handle(PaymentResponse $report): BillingPaymentUpdate
    {
        try {
            $update = DB::transaction(function () use ($report): BillingPaymentUpdate {
                $update = $this->applyBillingPaymentUpdate->handle($report);

                if ($update->becameApproved()) {
                    $this->applyPeriodOf($update->payment);
                }

                return $update;
            });
        } catch (BillingReportMismatch $mismatch) {
            // Refused as before; an approval refused is money nobody applied.
            if ($report->isApproved()) {
                $this->alertUnappliedApproval($report, $mismatch->getMessage(), $mismatch->context);
            }

            throw $mismatch;
        }

        if ($report->isApproved() && ! $update->transitioned && $this->wasClosedWithoutPayment($update->previousStatus)) {
            $payment = $update->payment;

            $this->alertUnappliedApproval($report, "Billing payment [{$payment->reference}] is already {$update->previousStatus->value}.", [
                'payment_id' => $payment->id,
                'reference' => $payment->reference,
                'provider' => $payment->provider,
                'provider_payment_id' => $payment->provider_payment_id,
                'status' => $update->previousStatus->value,
            ]);
        }

        return $update;
    }

    /**
     * Declined, cancelled or failed: the payment ended without the money.
     * An approval arriving after one of those cannot move it
     * (`PaymentStatus::canTransitionTo()`), yet says the money was taken.
     * An approval repeated on an approved payment is just a duplicate.
     */
    private function wasClosedWithoutPayment(PaymentStatus $status): bool
    {
        return $status->isFinal() && $status !== PaymentStatus::Approved;
    }

    /**
     * A provider says it took the money for one of the application's payments and the
     * payment could not take it: nothing is changed or activated here — that
     * is a person's decision, at the provider — but it is reported so somebody
     * makes it. Only reports that already passed the provider's own checks
     * reach this (a webhook's signature, or the provider's answer to the application
     * asking), so a forged event cannot raise it.
     *
     * Once per payment, transaction and reason: the provider retries what was
     * refused (Wompi: after 30 minutes, 3 hours and 24 hours), and every retry
     * would otherwise be another alert. Claimed outside any transaction, so a
     * rollback cannot release the claim; if the cache is lost, the worst case
     * is the same alert once more.
     *
     * @param  array<string, string|null>  $context
     */
    private function alertUnappliedApproval(PaymentResponse $report, string $reason, array $context): void
    {
        $claim = 'billing:unapplied-approval:'.hash('sha256', implode('|', [$report->provider, $report->reference, $report->paymentId, $reason]));

        if (! Cache::add($claim, true, now()->addDays(self::UNAPPLIED_APPROVAL_ALERT_DAYS))) {
            return;
        }

        Log::warning('A provider approved a billing payment that could not be applied; it may have to be refunded.', [
            ...$context,
            'reported_provider' => $report->provider,
            'reported_payment_id' => $report->paymentId,
            'reported_amount' => $report->amount,
            'reported_currency' => $report->currency,
            'reason' => $reason,
        ]);

        report(new BillingException("Billing payment [{$report->reference}] was approved by [{$report->provider}] as payment [{$report->paymentId}] but could not be applied: {$reason} Review it at [{$report->provider}] and refund it if it was charged."));
    }

    /**
     * The plan and interval are the payment's own columns — what was actually
     * charged — never the subscription's current plan and never the
     * payment's metadata, which a provider's report is merged into.
     */
    private function applyPeriodOf(BillingPayment $payment): void
    {
        $subscription = Subscription::query()->whereKey($payment->subscription_id)->with('business')->lockForUpdate()->firstOrFail();

        if ($payment->created_at !== null && $subscription->wasActivatedSince($payment->created_at)) {
            $this->leaveRefundDue($payment, $subscription);

            return;
        }

        $this->activateSubscription->handle($subscription->business, $payment->plan()->firstOrFail(), $payment->interval, $payment);

        $payment->forceFill(['applied_at' => now()])->save();
    }

    /**
     * Nothing a person can undo here: the provider took the money. Saying so
     * loudly, once — only the report that approved it gets this far — is
     * what lets an operator give it back.
     */
    private function leaveRefundDue(BillingPayment $payment, Subscription $subscription): void
    {
        $context = [
            'payment_id' => $payment->id,
            'reference' => $payment->reference,
            'provider' => $payment->provider,
            'provider_payment_id' => $payment->provider_payment_id,
            'subscription_id' => $subscription->id,
            'opened_at' => $payment->created_at?->toIso8601String(),
            'subscription_activated_at' => $subscription->activated_at?->toIso8601String(),
        ];

        DB::afterCommit(function () use ($payment, $context): void {
            Log::warning('An approved billing payment paid for a period that was already paid; it was not applied and is owed back.', $context);

            report(new BillingException("Billing payment [{$payment->reference}] was approved for a period another activation had already paid; refund it at [{$payment->provider}]."));
        });
    }
}
