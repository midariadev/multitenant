<?php

namespace Midariadev\Multitenant\Billing\Data;

use Midariadev\Multitenant\Billing\Enums\PaymentStatus;
use InvalidArgumentException;

/**
 * A checkout a provider opened: where to send the customer to pay.
 */
final readonly class CheckoutResponse
{
    /**
     * @param  string  $provider  The driver that opened it.
     * @param  string  $reference  the application's reference, as the request carried it.
     * @param  string|null  $checkoutId  The provider's identifier for the checkout, when it gives one before payment.
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $provider,
        public string $reference,
        public string $checkoutUrl,
        public PaymentStatus $status = PaymentStatus::Pending,
        public ?string $checkoutId = null,
        public array $metadata = [],
    ) {
        if (filter_var($checkoutUrl, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException("[{$checkoutUrl}] is not a checkout URL.");
        }
    }

    /**
     * A checkout ready for the customer, still waiting for them to pay.
     *
     * @param  array<string, mixed>  $metadata
     */
    public static function success(
        string $provider,
        string $reference,
        string $checkoutUrl,
        ?string $checkoutId = null,
        array $metadata = [],
    ): self {
        return new self($provider, $reference, $checkoutUrl, PaymentStatus::Pending, $checkoutId, $metadata);
    }

    /**
     * @return array{provider: string, reference: string, checkout_url: string, status: string, checkout_id: string|null, metadata: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'reference' => $this->reference,
            'checkout_url' => $this->checkoutUrl,
            'status' => $this->status->value,
            'checkout_id' => $this->checkoutId,
            'metadata' => $this->metadata,
        ];
    }
}
