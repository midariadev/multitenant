<?php

namespace Midariadev\Multitenant\Billing\Contracts;

use Midariadev\Multitenant\Billing\Data\CheckoutRequest;
use Midariadev\Multitenant\Billing\Data\CheckoutResponse;
use Midariadev\Multitenant\Billing\Data\PaymentResponse;
use Midariadev\Multitenant\Billing\Data\WebhookRequest;
use Midariadev\Multitenant\Billing\Data\WebhookResult;
use Midariadev\Multitenant\Billing\Exceptions\BillingException;

/**
 * What the application asks of a payment provider. A driver speaks the application's types on
 * this side and its provider's API on the other; amounts, states and
 * identifiers are translated inside the driver and never leak out of it.
 *
 * Only what every provider can do belongs here.
 */
interface BillingDriver
{
    /**
     * Open a hosted checkout where the customer pays the request's amount.
     *
     * @throws BillingException
     */
    public function createCheckout(CheckoutRequest $request): CheckoutResponse;

    /**
     * The payment as the provider knows it now, by the provider's own id —
     * the one a webhook or an earlier lookup brought back. Without that id,
     * use `findPaymentByReference()`.
     *
     * @throws BillingException
     */
    public function getPayment(string $paymentId): PaymentResponse;

    /**
     * The provider's payment for the application's reference, or null when the
     * provider has none — the way back to a payment whose provider id the application
     * never learnt, because the webhook that would have brought it was lost.
     *
     * The reference is the application's and unique per payment attempt, so it names
     * at most one payment. An answer that names another reference, or more
     * than one payment, is not an answer: the driver throws. It only reads;
     * applying the answer is the billing layer's job.
     *
     * @throws BillingException when the provider cannot answer, or answers ambiguously.
     */
    public function findPaymentByReference(string $reference): ?PaymentResponse;

    /**
     * Verify a notification the provider sent and say what it means.
     *
     * @throws BillingException when the notification cannot be trusted.
     */
    public function handleWebhook(WebhookRequest $request): WebhookResult;
}
