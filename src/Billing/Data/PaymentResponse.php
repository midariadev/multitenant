<?php

namespace Midariadev\Multitenant\Billing\Data;

use Midariadev\Multitenant\Billing\Enums\PaymentStatus;
use InvalidArgumentException;

/**
 * A payment as its provider reports it, translated into the application's terms.
 * The amount is in whole units of the currency, as on the checkout request.
 */
final readonly class PaymentResponse
{
    public string $currency;

    /**
     * @param  string  $provider  The driver that reported it.
     * @param  string  $paymentId  The provider's identifier for the payment, opaque to the application.
     * @param  string  $reference  the application's reference from the checkout request.
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $provider,
        public string $paymentId,
        public string $reference,
        public int $amount,
        string $currency,
        public PaymentStatus $status,
        public array $metadata = [],
    ) {
        if (trim($paymentId) === '') {
            throw new InvalidArgumentException('A payment needs the provider\'s id.');
        }

        if ($amount < 0) {
            throw new InvalidArgumentException("A payment amount cannot be negative, [{$amount}] given.");
        }

        $this->currency = Currency::normalize($currency);
    }

    public function isApproved(): bool
    {
        return $this->status === PaymentStatus::Approved;
    }

    /**
     * @return array{provider: string, payment_id: string, reference: string, amount: int, currency: string, status: string, metadata: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'payment_id' => $this->paymentId,
            'reference' => $this->reference,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'status' => $this->status->value,
            'metadata' => $this->metadata,
        ];
    }
}
