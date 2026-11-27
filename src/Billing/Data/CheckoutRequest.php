<?php

namespace Midariadev\Multitenant\Billing\Data;

use DateTimeInterface;
use InvalidArgumentException;

/**
 * A payment the application wants to collect, before any provider is involved.
 *
 * The amount is in whole units of the currency — 99900 COP, the same number a
 * plan's `monthly_price` holds — never in cents: each driver converts it to
 * whatever unit its provider expects.
 *
 * It is the total the customer pays, taxes included. `taxes` only says how
 * much of it each tax is — a breakdown a driver may pass on to its provider
 * — never something to add to it.
 */
final readonly class CheckoutRequest
{
    public string $currency;

    /**
     * @param  string  $reference  the application's own identifier for what is being paid; it comes back on the payment and the webhook.
     * @param  array<string, mixed>  $metadata
     * @param  DateTimeInterface|null  $expiresAt  When the checkout stops taking a payment. A driver whose provider can enforce it does; one that cannot ignores it.
     * @param  list<CheckoutTax>  $taxes  The taxes `amount` already includes, one per type. A driver that cannot represent them refuses the checkout.
     */
    public function __construct(
        public string $reference,
        public int $amount,
        string $currency,
        public ?string $customerEmail = null,
        public ?string $redirectUrl = null,
        public array $metadata = [],
        public ?DateTimeInterface $expiresAt = null,
        public array $taxes = [],
    ) {
        if (trim($reference) === '') {
            throw new InvalidArgumentException('A checkout needs a reference.');
        }

        if ($amount <= 0) {
            throw new InvalidArgumentException("A checkout amount must be positive, [{$amount}] given.");
        }

        $this->currency = Currency::normalize($currency);

        $this->guardTaxes($taxes, $amount);

        if ($customerEmail !== null && filter_var($customerEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException("[{$customerEmail}] is not an email address.");
        }

        if ($redirectUrl !== null && filter_var($redirectUrl, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException("[{$redirectUrl}] is not a URL.");
        }
    }

    /**
     * @return array{reference: string, amount: int, currency: string, customer_email: string|null, redirect_url: string|null, metadata: array<string, mixed>, expires_at: string|null, taxes: list<array{type: string, amount: int}>}
     */
    public function toArray(): array
    {
        return [
            'reference' => $this->reference,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'customer_email' => $this->customerEmail,
            'redirect_url' => $this->redirectUrl,
            'metadata' => $this->metadata,
            'expires_at' => $this->expiresAt?->format(DateTimeInterface::ATOM),
            'taxes' => array_map(fn (CheckoutTax $tax): array => $tax->toArray(), $this->taxes),
        ];
    }

    /**
     * Taxes are part of the total, so together they are less than it — the
     * price before them is never nothing — and each type appears once.
     *
     * @param  array<mixed>  $taxes
     */
    private function guardTaxes(array $taxes, int $amount): void
    {
        if (! array_is_list($taxes)) {
            throw new InvalidArgumentException('Checkout taxes must be a list.');
        }

        $types = [];
        $included = 0;

        foreach ($taxes as $tax) {
            if (! $tax instanceof CheckoutTax) {
                throw new InvalidArgumentException('Every checkout tax must be a '.CheckoutTax::class.'.');
            }

            if (isset($types[$tax->type->value])) {
                throw new InvalidArgumentException("The checkout names [{$tax->type->value}] more than once.");
            }

            $types[$tax->type->value] = true;
            $included += $tax->amount;
        }

        if ($included >= $amount) {
            throw new InvalidArgumentException("Taxes of [{$included}] cannot be included in an amount of [{$amount}].");
        }
    }
}
