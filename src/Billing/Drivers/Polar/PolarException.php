<?php

namespace Midariadev\Multitenant\Billing\Drivers\Polar;

use Midariadev\Multitenant\Billing\Exceptions\BillingException;
use Throwable;

/**
 * A `BillingException` that carries what went wrong with Polar in a form a
 * log line or Sentry can group on. Laravel reads `context()` when the
 * exception is reported. Neither the message nor the context ever holds the
 * access token or the webhook secret — only what Polar said and where.
 */
final class PolarException extends BillingException
{
    /**
     * @param  string  $kind  One of: configuration, unsupported, in_progress, timeout, connection, client_error, server_error, invalid_json, invalid_response, invalid_signature.
     * @param  array<string, scalar|null>  $details
     */
    public function __construct(
        string $message,
        public readonly string $kind,
        public readonly array $details = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * @return array<string, scalar|null>
     */
    public function context(): array
    {
        return ['provider' => PolarDriver::PROVIDER, 'kind' => $this->kind, ...$this->details];
    }
}
