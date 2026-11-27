<?php

namespace Midariadev\Multitenant\Actions\Billing;

use Midariadev\Multitenant\Billing\Data\PaymentResponse;
use Midariadev\Multitenant\Billing\Exceptions\BillingException;
use Midariadev\Multitenant\Billing\Exceptions\BillingReportMismatch;
use Midariadev\Multitenant\Models\BillingPayment;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Applies what a provider reports about a payment — from a webhook or from
 * asking it — to the row the application opened for it. Safe to call any number of
 * times with the same report:
 *
 * - it never creates a row: a report about a payment the application did not open is
 *   refused;
 * - the row is locked for the whole decision, so two reports racing are
 *   decided one after the other;
 * - only a pending payment moves (`PaymentStatus::canTransitionTo`), so a
 *   duplicate changes nothing and a late report cannot undo a final status;
 * - the provider's id is stored the first time it is heard, and the unique
 *   `(provider, provider_payment_id)` index refuses to give it to a second row.
 */
class ApplyBillingPaymentUpdate
{
    /**
     * @throws BillingException when the report does not match the payment it names.
     */
    public function handle(PaymentResponse $report): BillingPaymentUpdate
    {
        try {
            return DB::transaction(fn (): BillingPaymentUpdate => $this->apply($report));
        } catch (UniqueConstraintViolationException) {
            // Caught outside the transaction: inside it, PostgreSQL has
            // already aborted every statement that would follow. The only
            // unique column written here is the provider's id, so the report
            // names a transaction the application already holds for another payment.
            $payment = BillingPayment::byReference($report->reference);
            $holder = BillingPayment::byProviderPayment($report->provider, $report->paymentId);

            throw new BillingReportMismatch("Payment [{$report->paymentId}] of [{$report->provider}] is already recorded against another reference than [{$report->reference}].", [
                'payment_id' => $payment?->id,
                'reference' => $report->reference,
                'provider' => $report->provider,
                'provider_payment_id' => $payment?->provider_payment_id,
                'status' => $payment?->status->value,
                'held_by_payment_id' => $holder?->id,
                'held_by_reference' => $holder?->reference,
            ]);
        }
    }

    private function apply(PaymentResponse $report): BillingPaymentUpdate
    {
        $payment = $this->lockPaymentFor($report);

        $this->guardAgainstMismatch($payment, $report);

        $previous = $payment->status;
        $transitions = $previous->canTransitionTo($report->status);

        if ($payment->provider_payment_id === null) {
            $payment->provider_payment_id = $report->paymentId;
        }

        if ($transitions) {
            $payment->fill([
                'status' => $report->status,
                'metadata' => [...($payment->metadata ?? []), ...$report->metadata] ?: null,
                'paid_at' => $report->isApproved() ? now() : null,
            ]);
        }

        $payment->save();

        return new BillingPaymentUpdate($payment, $previous, $transitions);
    }

    /**
     * The payment is the one our reference names. The provider's id is never
     * used to find it: a report whose reference we do not know is not about a
     * payment we opened, whatever id it carries.
     */
    private function lockPaymentFor(PaymentResponse $report): BillingPayment
    {
        $payment = BillingPayment::query()->where('reference', $report->reference)->lockForUpdate()->first();

        if ($payment === null) {
            throw new BillingException("No billing payment matches reference [{$report->reference}] reported by [{$report->provider}].");
        }

        return $payment;
    }

    /**
     * A report that disagrees with the payment it names is not applied, even
     * to a pending one: a different provider, a different provider payment
     * or another amount means it is not about this attempt — or somebody is
     * trying to pay less.
     */
    private function guardAgainstMismatch(BillingPayment $payment, PaymentResponse $report): void
    {
        $mismatch = match (true) {
            $payment->provider !== $report->provider => "it was opened with [{$payment->provider}], not [{$report->provider}]",
            $payment->provider_payment_id !== null && $payment->provider_payment_id !== $report->paymentId => "it is payment [{$payment->provider_payment_id}], the report says [{$report->paymentId}]",
            $payment->amount !== $report->amount || $payment->currency !== $report->currency => "it is for {$payment->amount} {$payment->currency}, the report says {$report->amount} {$report->currency}",
            default => null,
        };

        if ($mismatch !== null) {
            throw new BillingReportMismatch("The report does not match billing payment [{$payment->reference}]: {$mismatch}.", [
                'payment_id' => $payment->id,
                'reference' => $payment->reference,
                'provider' => $payment->provider,
                'provider_payment_id' => $payment->provider_payment_id,
                'status' => $payment->status->value,
            ]);
        }
    }
}
