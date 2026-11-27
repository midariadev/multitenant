<?php

declare(strict_types=1);

namespace Midariadev\Multitenant\Support\Billing;

use RuntimeException;

/**
 * The tax treatment of what the application charges is not decided, or not written
 * down in a form it can charge by (`billing.tax`). Nothing may be charged
 * until it is.
 */
final class ChargeNotConfigured extends RuntimeException {}
