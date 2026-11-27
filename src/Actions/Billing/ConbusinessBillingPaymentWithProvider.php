<?php

namespace Midariadev\Multitenant\Actions\Billing;

use Midariadev\Multitenant\Billing\BillingManager;
use Midariadev\Multitenant\Billing\Data\PaymentResponse;
use Midariadev\Multitenant\Billing\Exceptions\BillingException;
use Midariadev\Multitenant\Models\BillingPayment;
use InvalidArgumentException;

/**
 * Asks a payment's own provider about one of its transactions and settles the
 * payment with the answer — if, and only if, the answer is about this
 * payment.
 *
 * The id may come from somewhere the application does not control (the provider
 * appends it to the URL it sends the customer back to), so it is only ever a
 * question: the provider's answer decides, and it must name this payment's
 * reference, this payment's provider and the very transaction that was asked
 * about. An id that exists at the provider but belongs to another payment —
 * the application's or anybody's — changes nothing. What follows is the webhook's own
 * path, `SettleBillingPayment`, so amounts, transitions, the provider id and
 * activation are decided there and nowhere else.
 *
 * The provider is asked either by its own id (`getPayment()`) or, when
 * the application never learnt that id, by the application's reference
 * (`findPaymentByReference()`); both answers go through the same checks.
 *
 * A payment that is no longer Pending is not asked about at all.
 */
class ConbusinessBillingPaymentWithProvider
{
    /**
     * Ids are opaque, but no provider's are long or made of anything but
     * these; anything else is refused before a request is built from it.
     */
    private const PROVIDER_PAYMENT_ID = '/^[A-Za-z0-9._:-]{1,128}$/';

    public function __construct(
        private BillingManager $billing,
        private SettleBillingPayment $settleBillingPayment,
    ) {}

    /**
     * @throws BillingException when the provider cannot answer, or answers about something else; the payment is untouched.
     * @throws InvalidArgumentException when the payment's provider is not configured.
     */
    public function handle(BillingPayment $payment, string $providerPaymentId): BillingPaymentUpdate
    {
        if ($payment->status->isFinal()) {
            return new BillingPaymentUpdate($payment, $payment->status, false);
        }

        if (preg_match(self::PROVIDER_PAYMENT_ID, $providerPaymentId) !== 1) {
            throw new BillingException('The provider payment id is not one any provider would issue.');
        }

        if ($payment->provider_payment_id !== null && $payment->provider_payment_id !== $providerPaymentId) {
            throw new BillingException("Billing payment [{$payment->reference}] is already payment [{$payment->provider_payment_id}], not [{$providerPaymentId}].");
        }

        $report = $this->billing->driver($payment->provider)->getPayment($providerPaymentId);

        return $this->settleIfAbout($payment, $report, $providerPaymentId);
    }

    /**
     * Find the payment at its provider by the application's reference and settle it —
     * for a payment whose provider id never arrived. Null when the provider
     * has no payment for the reference; the payment is then left as it is.
     * Whatever the provider found, its id is stored on the way, so the next
     * look can ask by id.
     *
     * @throws BillingException when the provider cannot answer, or answers about something else; the payment is untouched.
     * @throws InvalidArgumentException when the payment's provider is not configured.
     */
    public function handleByReference(BillingPayment $payment): ?BillingPaymentUpdate
    {
        if ($payment->status->isFinal()) {
            return new BillingPaymentUpdate($payment, $payment->status, false);
        }

        $report = $this->billing->driver($payment->provider)->findPaymentByReference($payment->reference);

        if ($report === null) {
            return null;
        }

        return $this->settleIfAbout($payment, $report, $payment->provider_payment_id);
    }

    /**
     * Settle the payment with the provider's answer, once the answer is shown
     * to be about it: its provider, its reference and, when one is known or
     * was asked about, its provider id. Amount, currency and the transition
     * are `SettleBillingPayment`'s to check.
     */
    private function settleIfAbout(BillingPayment $payment, PaymentResponse $report, ?string $providerPaymentId): BillingPaymentUpdate
    {
        $mismatch = match (true) {
            $report->provider !== $payment->provider => "the answer came from [{$report->provider}]",
            $providerPaymentId !== null && $report->paymentId !== $providerPaymentId => "the answer is about payment [{$report->paymentId}]",
            $report->reference !== $payment->reference => "payment [{$report->paymentId}] belongs to [{$report->reference}]",
            default => null,
        };

        if ($mismatch !== null) {
            throw new BillingException("The provider's answer is not about billing payment [{$payment->reference}]: {$mismatch}.");
        }

        return $this->settleBillingPayment->handle($report);
    }
}
