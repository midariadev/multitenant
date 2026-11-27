<?php

namespace Midariadev\Multitenant\Billing\Exceptions;

use RuntimeException;

/**
 * Anything a payment provider could not do: refused credentials, a checkout
 * that was not created, a webhook whose signature does not match. Drivers
 * throw this rather than their HTTP client's exceptions, so callers handle
 * one type whatever the provider.
 */
class BillingException extends RuntimeException {}
