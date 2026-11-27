<?php

namespace Midariadev\Multitenant\Billing\Data;

/**
 * One page of a provider's refunds, newest first, and where it is in the list.
 */
final readonly class ProviderRefundPage
{
    /**
     * @param  list<ProviderRefund>  $refunds
     */
    public function __construct(
        public array $refunds,
        public int $page,
        public int $lastPage,
    ) {}

    public function hasMore(): bool
    {
        return $this->page < $this->lastPage;
    }
}
