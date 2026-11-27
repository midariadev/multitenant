<?php

namespace Midariadev\Multitenant\Billing\Contracts;

use Midariadev\Multitenant\Billing\Data\ProviderDisputePage;
use Midariadev\Multitenant\Billing\Data\ProviderRefund;
use Midariadev\Multitenant\Billing\Data\ProviderRefundPage;
use Midariadev\Multitenant\Billing\Data\RefundedTransaction;
use Midariadev\Multitenant\Billing\Exceptions\BillingException;

/**
 * What a provider that can give money back offers for finding the refunds
 * and disputes its webhooks did not bring (`ReconcileBillingPaymentRefunds`).
 * Not every provider can, so it is not part of `BillingDriver`: a driver
 * implements this as well when it does.
 *
 * Every method is one request to the provider, so the caller decides how many
 * it makes in a run. Each only reads, and answers in the application's terms —
 * amounts in minor units, exactly — or throws: an answer that is incomplete,
 * or whose amounts or currency cannot be trusted, is never handed back as
 * one.
 */
interface ReconcilesRefunds
{
    /**
     * Whether the provider is configured well enough to be asked at all: a
     * provider the application does not use in this environment is skipped, not
     * reported as failing every hour.
     */
    public function canReconcileRefunds(): bool;

    /**
     * One page of the provider's refunds, newest first.
     *
     * @throws BillingException
     */
    public function refundsPage(int $page, int $perPage): ProviderRefundPage;

    /**
     * Every refund of one transaction, whatever its status. Throws when the
     * provider has more of them than one answer can carry.
     *
     * @return list<ProviderRefund>
     *
     * @throws BillingException
     */
    public function refundsOfTransaction(string $transactionId): array;

    /**
     * The transaction as the provider knows it now, by the provider's own id.
     *
     * @throws BillingException
     */
    public function refundedTransaction(string $transactionId): RefundedTransaction;

    /**
     * One page of the provider's disputes.
     *
     * @throws BillingException
     */
    public function disputesPage(int $page, int $perPage): ProviderDisputePage;

    /**
     * Whether an error the provider raised says the credentials are refused
     * (401/403): the run stops, a person has to fix them.
     */
    public function isUnauthorized(BillingException $exception): bool;

    /**
     * Whether an error says the provider is rate limiting: the run stops and
     * leaves the rest to the next one.
     */
    public function isRateLimited(BillingException $exception): bool;

    /**
     * When the provider said to come back, in seconds, if it did.
     */
    public function retryAfterSeconds(BillingException $exception): ?int;
}
