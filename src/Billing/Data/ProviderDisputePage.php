<?php

namespace Midariadev\Multitenant\Billing\Data;

/**
 * One page of a provider's disputes, and where it is in the list.
 */
final readonly class ProviderDisputePage
{
    /**
     * @param  list<ProviderDispute>  $disputes
     */
    public function __construct(
        public array $disputes,
        public int $page,
        public int $lastPage,
    ) {}

    public function hasMore(): bool
    {
        return $this->page < $this->lastPage;
    }
}
