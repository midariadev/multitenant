<?php

namespace Midariadev\Multitenant\Billing\Data;

/**
 * What a verified webhook means to the application: either news about a payment, or
 * something the provider reports that the application does not act on. A notification
 * that cannot be trusted never becomes one — the driver throws instead.
 */
final readonly class WebhookResult
{
    /**
     * @param  string|null  $eventId  The provider's identifier for the notification, for deduplicating retries.
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $provider,
        public ?PaymentResponse $payment = null,
        public ?string $eventId = null,
        public array $metadata = [],
    ) {}

    /**
     * A notification about a payment.
     *
     * @param  array<string, mixed>  $metadata
     */
    public static function forPayment(string $provider, PaymentResponse $payment, ?string $eventId = null, array $metadata = []): self
    {
        return new self($provider, $payment, $eventId, $metadata);
    }

    /**
     * A genuine notification the application has nothing to do with.
     *
     * @param  array<string, mixed>  $metadata
     */
    public static function ignored(string $provider, ?string $eventId = null, array $metadata = []): self
    {
        return new self($provider, null, $eventId, $metadata);
    }

    public function isIgnored(): bool
    {
        return $this->payment === null;
    }
}
