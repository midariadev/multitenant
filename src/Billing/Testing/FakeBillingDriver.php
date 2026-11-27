<?php

namespace Midariadev\Multitenant\Billing\Testing;

use Midariadev\Multitenant\Billing\Contracts\BillingDriver;
use Midariadev\Multitenant\Billing\Data\CheckoutRequest;
use Midariadev\Multitenant\Billing\Data\CheckoutResponse;
use Midariadev\Multitenant\Billing\Data\PaymentResponse;
use Midariadev\Multitenant\Billing\Data\WebhookRequest;
use Midariadev\Multitenant\Billing\Data\WebhookResult;
use Midariadev\Multitenant\Billing\Enums\PaymentStatus;
use Midariadev\Multitenant\Billing\Exceptions\BillingException;
use BackedEnum;
use Closure;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Assert as PHPUnit;
use Throwable;

/**
 * The driver `Billing::fake()` puts in place of every provider. It honours
 * the same contract as a real driver, records what it was asked, answers
 * deterministically, and can be told to answer or fail otherwise.
 *
 * Every call is recorded before it answers, a failing one included: a test
 * can assert that a checkout was attempted even when it was told to fail.
 */
class FakeBillingDriver implements BillingDriver
{
    public const PROVIDER = 'fake';

    /** @var list<CheckoutRequest> */
    private array $checkouts = [];

    /** @var list<string> */
    private array $paymentQueries = [];

    /** @var list<WebhookRequest> */
    private array $webhooks = [];

    /** @var list<string> */
    private array $referenceSearches = [];

    /** @var PaymentResponse|(Closure(string): (PaymentResponse|null))|null */
    private PaymentResponse|Closure|null $referenceSearchResponse = null;

    private ?Throwable $referenceSearchFailure = null;

    /** @var CheckoutResponse|(Closure(CheckoutRequest): CheckoutResponse)|null */
    private CheckoutResponse|Closure|null $checkoutResponse = null;

    /** @var PaymentResponse|(Closure(string): PaymentResponse)|null */
    private PaymentResponse|Closure|null $paymentResponse = null;

    /** @var WebhookResult|(Closure(WebhookRequest): WebhookResult)|null */
    private WebhookResult|Closure|null $webhookResult = null;

    private ?Throwable $checkoutFailure = null;

    private ?Throwable $paymentFailure = null;

    private ?Throwable $webhookFailure = null;

    /**
     * Unless told otherwise, a pending checkout at a URL built from the
     * reference, numbered in the order checkouts were created.
     */
    public function createCheckout(CheckoutRequest $request): CheckoutResponse
    {
        $this->checkouts[] = $request;

        if ($this->checkoutFailure !== null) {
            throw $this->checkoutFailure;
        }

        if ($this->checkoutResponse instanceof Closure) {
            return ($this->checkoutResponse)($request);
        }

        return $this->checkoutResponse ?? CheckoutResponse::success(
            provider: self::PROVIDER,
            reference: $request->reference,
            checkoutUrl: 'https://billing.test/checkout/'.rawurlencode($request->reference),
            checkoutId: 'fake-checkout-'.count($this->checkouts),
        );
    }

    /**
     * Unless told otherwise, the latest checkout as a pending payment; with no
     * checkout to describe, the payment is not found, as a provider would say.
     */
    public function getPayment(string $paymentId): PaymentResponse
    {
        $this->paymentQueries[] = $paymentId;

        if ($this->paymentFailure !== null) {
            throw $this->paymentFailure;
        }

        if ($this->paymentResponse instanceof Closure) {
            return ($this->paymentResponse)($paymentId);
        }

        if ($this->paymentResponse !== null) {
            return $this->paymentResponse;
        }

        $checkout = Arr::last($this->checkouts);

        if ($checkout === null) {
            throw new BillingException("Payment [{$paymentId}] was not found. Create a checkout first or call getPaymentReturns().");
        }

        return new PaymentResponse(
            provider: self::PROVIDER,
            paymentId: $paymentId,
            reference: $checkout->reference,
            amount: $checkout->amount,
            currency: $checkout->currency,
            status: PaymentStatus::Pending,
        );
    }

    /**
     * Unless told otherwise, the provider has no payment for the reference.
     */
    public function findPaymentByReference(string $reference): ?PaymentResponse
    {
        $this->referenceSearches[] = $reference;

        if ($this->referenceSearchFailure !== null) {
            throw $this->referenceSearchFailure;
        }

        if ($this->referenceSearchResponse instanceof Closure) {
            return ($this->referenceSearchResponse)($reference);
        }

        return $this->referenceSearchResponse;
    }

    /**
     * Unless told otherwise, every notification is genuine and ignored.
     */
    public function handleWebhook(WebhookRequest $request): WebhookResult
    {
        $this->webhooks[] = $request;

        if ($this->webhookFailure !== null) {
            throw $this->webhookFailure;
        }

        if ($this->webhookResult instanceof Closure) {
            return ($this->webhookResult)($request);
        }

        return $this->webhookResult ?? WebhookResult::ignored(self::PROVIDER);
    }

    /**
     * @param  CheckoutResponse|(Closure(CheckoutRequest): CheckoutResponse)  $response
     */
    public function createCheckoutReturns(CheckoutResponse|Closure $response): static
    {
        $this->checkoutResponse = $response;
        $this->checkoutFailure = null;

        return $this;
    }

    public function createCheckoutFails(?Throwable $exception = null): static
    {
        $this->checkoutFailure = $exception ?? new BillingException('The fake billing provider refused the checkout.');

        return $this;
    }

    /**
     * @param  PaymentResponse|(Closure(string): PaymentResponse)  $response
     */
    public function getPaymentReturns(PaymentResponse|Closure $response): static
    {
        $this->paymentResponse = $response;
        $this->paymentFailure = null;

        return $this;
    }

    public function getPaymentFails(?Throwable $exception = null): static
    {
        $this->paymentFailure = $exception ?? new BillingException('The fake billing provider could not report the payment.');

        return $this;
    }

    /**
     * Null says the provider has no payment for the reference.
     *
     * @param  PaymentResponse|(Closure(string): (PaymentResponse|null))|null  $response
     */
    public function findPaymentByReferenceReturns(PaymentResponse|Closure|null $response): static
    {
        $this->referenceSearchResponse = $response;
        $this->referenceSearchFailure = null;

        return $this;
    }

    public function findPaymentByReferenceFails(?Throwable $exception = null): static
    {
        $this->referenceSearchFailure = $exception ?? new BillingException('The fake billing provider could not search for the reference.');

        return $this;
    }

    /**
     * @param  WebhookResult|(Closure(WebhookRequest): WebhookResult)  $result
     */
    public function handleWebhookReturns(WebhookResult|Closure $result): static
    {
        $this->webhookResult = $result;
        $this->webhookFailure = null;

        return $this;
    }

    public function handleWebhookFails(?Throwable $exception = null): static
    {
        $this->webhookFailure = $exception ?? new BillingException('The fake billing provider rejected the webhook.');

        return $this;
    }

    /**
     * @return list<CheckoutRequest>
     */
    public function checkouts(): array
    {
        return $this->checkouts;
    }

    /**
     * @return list<string>
     */
    public function paymentQueries(): array
    {
        return $this->paymentQueries;
    }

    /**
     * @return list<WebhookRequest>
     */
    public function webhooks(): array
    {
        return $this->webhooks;
    }

    /**
     * @return list<string>
     */
    public function referenceSearches(): array
    {
        return $this->referenceSearches;
    }

    /**
     * At least one checkout was created, matching the given attributes (dot
     * notation reaches into metadata) or callback when there is one.
     *
     * @param  array<string, mixed>|(Closure(CheckoutRequest): bool)|null  $expected
     */
    public function assertCheckoutCreated(array|Closure|null $expected = null): static
    {
        PHPUnit::assertNotEmpty(
            $this->matchingCheckouts($expected),
            $this->failure('Expected Billing checkout to be created', $expected, $this->describeCheckouts()),
        );

        return $this;
    }

    /**
     * @param  array<string, mixed>|(Closure(CheckoutRequest): bool)|null  $expected
     */
    public function assertCheckoutCreatedTimes(int $times, array|Closure|null $expected = null): static
    {
        $count = count($this->matchingCheckouts($expected));

        PHPUnit::assertSame(
            $times,
            $count,
            $this->failure("Expected Billing checkout to be created {$times} time(s), it was created {$count} time(s)", $expected, $this->describeCheckouts()),
        );

        return $this;
    }

    /**
     * @param  array<string, mixed>|(Closure(CheckoutRequest): bool)|null  $expected
     */
    public function assertCheckoutNotCreated(array|Closure|null $expected = null): static
    {
        PHPUnit::assertEmpty(
            $this->matchingCheckouts($expected),
            $this->failure('Expected no Billing checkout to be created', $expected, $this->describeCheckouts()),
        );

        return $this;
    }

    public function assertPaymentQueried(?string $paymentId = null): static
    {
        $matches = array_filter($this->paymentQueries, fn (string $queried): bool => $paymentId === null || $queried === $paymentId);

        PHPUnit::assertNotEmpty(
            $matches,
            $this->failure(
                'Expected Billing payment to be queried',
                $paymentId === null ? null : ['payment_id' => $paymentId],
                array_map(fn (string $queried): string => "payment_id: {$queried}", $this->paymentQueries),
            ),
        );

        return $this;
    }

    public function assertPaymentSearchedByReference(?string $reference = null): static
    {
        PHPUnit::assertNotEmpty(
            $this->searchesFor($reference),
            $this->failure(
                'Expected Billing payment to be searched for by reference',
                $reference === null ? null : ['reference' => $reference],
                array_map(fn (string $searched): string => "reference: {$searched}", $this->referenceSearches),
            ),
        );

        return $this;
    }

    public function assertPaymentNotSearchedByReference(?string $reference = null): static
    {
        PHPUnit::assertEmpty(
            $this->searchesFor($reference),
            $this->failure(
                'Expected no Billing payment to be searched for by reference',
                $reference === null ? null : ['reference' => $reference],
                array_map(fn (string $searched): string => "reference: {$searched}", $this->referenceSearches),
            ),
        );

        return $this;
    }

    /**
     * At least one webhook was handled, its payload matching the given
     * attributes (dot notation) or callback when there is one.
     *
     * @param  array<string, mixed>|(Closure(WebhookRequest): bool)|null  $expected
     */
    public function assertWebhookHandled(array|Closure|null $expected = null): static
    {
        $matches = array_filter($this->webhooks, fn (WebhookRequest $webhook): bool => match (true) {
            $expected === null => true,
            $expected instanceof Closure => $expected($webhook) === true,
            default => $this->matches($webhook->payload, $expected),
        });

        PHPUnit::assertNotEmpty(
            $matches,
            $this->failure(
                'Expected Billing webhook to be handled',
                $expected,
                array_map(fn (WebhookRequest $webhook): string => $this->describe($webhook->payload), $this->webhooks),
            ),
        );

        return $this;
    }

    /**
     * No checkout, payment query, reference search or webhook reached the billing provider.
     */
    public function assertNothingDispatched(): static
    {
        $calls = [
            ...array_map(fn (CheckoutRequest $checkout): string => 'createCheckout: '.$this->describe($checkout->toArray()), $this->checkouts),
            ...array_map(fn (string $paymentId): string => "getPayment: {$paymentId}", $this->paymentQueries),
            ...array_map(fn (string $reference): string => "findPaymentByReference: {$reference}", $this->referenceSearches),
            ...array_map(fn (WebhookRequest $webhook): string => 'handleWebhook: '.$this->describe($webhook->payload), $this->webhooks),
        ];

        PHPUnit::assertEmpty($calls, $this->failure('Expected nothing to be sent to the billing provider', null, $calls));

        return $this;
    }

    /**
     * @return list<string>
     */
    private function searchesFor(?string $reference): array
    {
        return array_values(array_filter($this->referenceSearches, fn (string $searched): bool => $reference === null || $searched === $reference));
    }

    /**
     * @param  array<string, mixed>|(Closure(CheckoutRequest): bool)|null  $expected
     * @return list<CheckoutRequest>
     */
    private function matchingCheckouts(array|Closure|null $expected): array
    {
        return array_values(array_filter($this->checkouts, fn (CheckoutRequest $checkout): bool => match (true) {
            $expected === null => true,
            $expected instanceof Closure => $expected($checkout) === true,
            default => $this->matches($checkout->toArray(), $expected),
        }));
    }

    /**
     * Whether every expected key is present with the same value. Keys use the
     * snake_case names of `toArray()` and may use dot notation; an enum is
     * compared by its value.
     *
     * @param  array<string, mixed>  $actual
     * @param  array<string, mixed>  $expected
     */
    private function matches(array $actual, array $expected): bool
    {
        foreach ($expected as $key => $value) {
            if (! Arr::has($actual, $key)) {
                return false;
            }

            if ($value instanceof BackedEnum) {
                $value = $value->value;
            }

            if (Arr::get($actual, $key) !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function describeCheckouts(): array
    {
        return array_map(fn (CheckoutRequest $checkout): string => $this->describe($checkout->toArray()), $this->checkouts);
    }

    /**
     * @param  array<string, mixed>|Closure|null  $expected
     * @param  list<string>  $calls
     */
    private function failure(string $headline, array|Closure|null $expected, array $calls): string
    {
        $lines = [match (true) {
            $expected === null => $headline.'.',
            $expected instanceof Closure => $headline.' matching the given callback.',
            default => $headline.' with:',
        }];

        if (is_array($expected)) {
            $lines[] = '';

            foreach ($expected as $key => $value) {
                $lines[] = "  {$key}: ".$this->export($value);
            }
        }

        $lines[] = '';
        $lines[] = 'Actual calls:';
        $lines[] = '';

        if ($calls === []) {
            $lines[] = '  (none)';
        }

        foreach ($calls as $index => $call) {
            $lines[] = '  #'.($index + 1).' '.$call;
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<array-key, mixed>  $attributes
     */
    private function describe(array $attributes): string
    {
        $parts = [];

        foreach ($attributes as $key => $value) {
            $parts[] = "{$key}: ".$this->export($value);
        }

        return implode(', ', $parts);
    }

    private function export(mixed $value): string
    {
        return match (true) {
            $value instanceof BackedEnum => (string) $value->value,
            is_string($value) => $value,
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        };
    }
}
