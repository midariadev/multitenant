<?php

namespace Midariadev\Multitenant\Billing\Exceptions;

/**
 * A provider's report names a payment the application opened but disagrees with it —
 * another provider, another transaction, another amount or currency — so it
 * is not applied. Still a `BillingException`, so every caller that refuses a
 * report goes on refusing this one; it only says which payment it was about,
 * for whoever has to look into it.
 */
class BillingReportMismatch extends BillingException
{
    /**
     * @param  array<string, string|null>  $context  Ids and statuses only: never the customer or the provider's metadata.
     */
    public function __construct(string $message, public readonly array $context = [])
    {
        parent::__construct($message);
    }
}
