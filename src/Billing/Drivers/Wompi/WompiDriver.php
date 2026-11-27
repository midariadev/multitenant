<?php

namespace Midariadev\Multitenant\Billing\Drivers\Wompi;

use Midariadev\Multitenant\Billing\Contracts\BillingDriver;
use Midariadev\Multitenant\Billing\Data\CheckoutRequest;
use Midariadev\Multitenant\Billing\Data\CheckoutResponse;
use Midariadev\Multitenant\Billing\Data\PaymentResponse;
use Midariadev\Multitenant\Billing\Data\WebhookRequest;
use Midariadev\Multitenant\Billing\Data\WebhookResult;
use Midariadev\Multitenant\Billing\Enums\PaymentStatus;
use Midariadev\Multitenant\Billing\Enums\TaxType;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use JsonException;

/**
 * Wompi (Colombia), translated to the application's billing types and back.
 *
 * - A checkout is Wompi's Web Checkout: a signed URL, built here without
 *   calling Wompi. The transaction only exists once the customer pays, so no
 *   transaction id is known yet. With `checkout_expiration` on, the URL
 *   carries the attempt's expiry (`expiration-time`), signed with it.
 *   `amount-in-cents` is the total the customer pays, taxes included, and
 *   it is what the integrity signature covers. With `tax_breakdown` on, the
 *   VAT inside that total is also sent as `tax-in-cents:vat` — a breakdown
 *   Wompi documents as never added to the total; off, it is not sent.
 * - A payment is read from `GET /transactions/{id}` with the private key,
 *   or found by the application's reference with `GET /transactions?reference=`.
 * - An event is trusted only once its checksum matches, recomputed from the
 *   properties the event itself names.
 *
 * Everything Wompi-shaped stays in this directory: amounts in cents, its
 * statuses, its signatures and its field names. The driver reports what Wompi
 * says and nothing more — matching a report to a payment is the billing
 * layer's job.
 *
 * @see https://docs.wompi.co/docs/colombia/widget-checkout-web/
 * @see https://docs.wompi.co/docs/colombia/transacciones/
 * @see https://docs.wompi.co/docs/colombia/eventos/
 */
class WompiDriver implements BillingDriver
{
    public const PROVIDER = 'wompi';

    /**
     * The only currency Wompi's Web Checkout takes, and how many of its cents
     * make one unit.
     */
    private const CENTS_PER_UNIT = ['COP' => 100];

    private const STATUSES = [
        'PENDING' => PaymentStatus::Pending,
        'APPROVED' => PaymentStatus::Approved,
        'DECLINED' => PaymentStatus::Declined,
        'VOIDED' => PaymentStatus::Cancelled,
        'ERROR' => PaymentStatus::Failed,
    ];

    private const DEFAULT_TIMEOUT = 15;

    /**
     * @param  array<string, mixed>  $config  The `billing.drivers.wompi` entry.
     */
    public function __construct(protected array $config = []) {}

    public function createCheckout(CheckoutRequest $request): CheckoutResponse
    {
        $amountInCents = $this->toCents($request->amount, $request->currency);
        $expiration = $this->expirationOf($request);

        $parameters = [
            'public-key' => $this->setting('public_key'),
            'currency' => $request->currency,
            'amount-in-cents' => $amountInCents,
            'reference' => $request->reference,
            'signature:integrity' => $this->integritySignature($request->reference, $amountInCents, $request->currency, $expiration),
        ];

        if ($expiration !== null) {
            $parameters['expiration-time'] = $expiration;
        }

        foreach ($this->taxBreakdownOf($request) as $parameter => $taxInCents) {
            $parameters[$parameter] = $taxInCents;
        }

        if ($request->redirectUrl !== null) {
            $parameters['redirect-url'] = $request->redirectUrl;
        }

        if ($request->customerEmail !== null) {
            $parameters['customer-data:email'] = $request->customerEmail;
        }

        $base = $this->setting('checkout_url');

        return CheckoutResponse::success(
            provider: self::PROVIDER,
            reference: $request->reference,
            checkoutUrl: $base.(str_contains($base, '?') ? '&' : '?').http_build_query($parameters, '', '&', PHP_QUERY_RFC3986),
        );
    }

    public function getPayment(string $paymentId): PaymentResponse
    {
        if (trim($paymentId) === '') {
            throw new WompiException('A Wompi transaction id is required.', 'invalid_response');
        }

        $endpoint = 'GET /transactions/'.$paymentId;
        $response = $this->get('transactions/'.rawurlencode($paymentId), $endpoint);
        $body = $this->decode($response, $endpoint);

        if (! is_array($body['data'] ?? null)) {
            throw new WompiException("Wompi answered [{$endpoint}] without a transaction.", 'invalid_response', ['endpoint' => $endpoint]);
        }

        /** @var array<string, mixed> $transaction */
        $transaction = $body['data'];

        return $this->paymentFrom($transaction, $endpoint);
    }

    /**
     * `GET /transactions?reference=` with the private key. It is how a
     * payment whose transaction id never reached the application is found again.
     * the application's reference is unique per attempt, and Wompi requires it to be
     * unique per transaction — but that is not taken on trust (below).
     *
     * The answer is a list. An empty one is a plain "no such transaction",
     * not an error. Every transaction in it must carry exactly the reference
     * asked about and parse like any other, and they must all be the same
     * transaction: two different ones for one reference are ambiguous, and
     * neither is picked.
     *
     * Wompi's public reference only documents `GET /transactions/{id}`. This
     * filter was checked against the sandbox on 2026-10-04 with a real
     * approved transaction: `?reference=` answered `{"data": [ … ]}`, while
     * `GET /transactions/{reference}` answered 404 — that path takes the
     * transaction id only, so a reference must never be put there. Any shape
     * other than a list is refused, so the payment stays Pending rather than
     * being settled on a guess.
     */
    public function findPaymentByReference(string $reference): ?PaymentResponse
    {
        if (trim($reference) === '') {
            throw new WompiException('A reference is required to look a Wompi transaction up.', 'invalid_response');
        }

        $endpoint = 'GET /transactions?reference='.$reference;
        $body = $this->decode($this->get('transactions', $endpoint, ['reference' => $reference]), $endpoint);
        $transactions = $body['data'] ?? null;

        if (! is_array($transactions) || ! array_is_list($transactions)) {
            throw new WompiException("Wompi answered [{$endpoint}] without a list of transactions.", 'invalid_response', ['endpoint' => $endpoint]);
        }

        /** @var array<string, PaymentResponse> $payments */
        $payments = [];

        foreach ($transactions as $transaction) {
            if (! is_array($transaction)) {
                throw new WompiException("Wompi answered [{$endpoint}] with something that is not a transaction.", 'invalid_response', ['endpoint' => $endpoint]);
            }

            /** @var array<string, mixed> $transaction */
            $payment = $this->paymentFrom($transaction, $endpoint);

            if ($payment->reference !== $reference) {
                throw new WompiException("Wompi answered [{$endpoint}] with a transaction of [{$payment->reference}].", 'invalid_response', ['endpoint' => $endpoint]);
            }

            if (isset($payments[$payment->paymentId]) && $payments[$payment->paymentId]->toArray() !== $payment->toArray()) {
                throw new WompiException("Wompi answered [{$endpoint}] with two versions of transaction [{$payment->paymentId}].", 'invalid_response', ['endpoint' => $endpoint]);
            }

            $payments[$payment->paymentId] = $payment;
        }

        if (count($payments) > 1) {
            throw new WompiException("Wompi answered [{$endpoint}] with ".count($payments).' different transactions for one reference.', 'invalid_response', ['endpoint' => $endpoint, 'transactions' => count($payments)]);
        }

        return array_values($payments)[0] ?? null;
    }

    /**
     * Only `transaction.updated` is about a payment; any other genuine event
     * is acknowledged and ignored. An event whose checksum does not match is
     * never either: it is refused.
     */
    public function handleWebhook(WebhookRequest $request): WebhookResult
    {
        $checksum = $this->verifiedChecksum($request);
        $payload = $request->payload;
        $event = is_string($payload['event'] ?? null) ? $payload['event'] : null;

        if ($event !== 'transaction.updated') {
            return WebhookResult::ignored(self::PROVIDER, $checksum, ['event' => $event]);
        }

        $transaction = Arr::get($payload, 'data.transaction');

        if (! is_array($transaction)) {
            throw new WompiException('The Wompi event carries no transaction.', 'invalid_response', ['event' => $event]);
        }

        /** @var array<string, mixed> $transaction */
        $payment = $this->paymentFrom($transaction, 'event '.$event, array_filter([
            'event' => $event,
            'environment' => is_string($payload['environment'] ?? null) ? $payload['environment'] : null,
            'sent_at' => is_string($payload['sent_at'] ?? null) ? $payload['sent_at'] : null,
        ], fn (?string $value): bool => $value !== null));

        return WebhookResult::forPayment(self::PROVIDER, $payment, $checksum);
    }

    /**
     * Whole units to Wompi's cents, in integers all the way: a float would
     * round some amounts by a peso.
     */
    private function toCents(int $amount, string $currency): int
    {
        $centsPerUnit = self::CENTS_PER_UNIT[$currency] ?? throw new WompiException("Wompi does not take payments in [{$currency}].", 'unsupported', ['currency' => $currency]);

        if ($amount <= 0) {
            throw new WompiException("A Wompi amount must be positive, [{$amount}] given.", 'unsupported');
        }

        if ($amount > intdiv(PHP_INT_MAX, $centsPerUnit)) {
            throw new WompiException("The amount [{$amount}] is too large to express in cents.", 'unsupported');
        }

        return $amount * $centsPerUnit;
    }

    /**
     * Wompi's cents back to whole units. Anything but an exact number of
     * units is not a price the application asked for, so it is not taken as one.
     */
    private function fromCents(int $amountInCents, string $currency, string $source): int
    {
        $centsPerUnit = self::CENTS_PER_UNIT[$currency] ?? throw new WompiException("Wompi reported [{$currency}], which the application does not take.", 'invalid_response', ['source' => $source, 'currency' => $currency]);

        if ($amountInCents < 0 || $amountInCents % $centsPerUnit !== 0) {
            throw new WompiException("Wompi reported [{$amountInCents}] cents of {$currency}, which is not a whole amount.", 'invalid_response', ['source' => $source]);
        }

        return intdiv($amountInCents, $centsPerUnit);
    }

    /**
     * SHA-256 of reference, amount in cents, currency, the expiration when
     * one is sent, and the integrity secret, in that order, as lowercase hex.
     * The expiration is signed exactly as it travels in `expiration-time`.
     */
    private function integritySignature(string $reference, int $amountInCents, string $currency, ?string $expiration = null): string
    {
        return hash('sha256', $reference.$amountInCents.$currency.($expiration ?? '').$this->setting('integrity_secret'));
    }

    /**
     * The taxes the total includes, as Wompi's Web Checkout names them
     * (`tax-in-cents:vat`), in cents like the amount. Only sent when
     * `tax_breakdown` is on: it changes nothing Wompi charges, and how Wompi
     * shows and signs it is still to be checked against the sandbox.
     *
     * @return array<string, int>
     */
    private function taxBreakdownOf(CheckoutRequest $request): array
    {
        if ($request->taxes === [] || ($this->config['tax_breakdown'] ?? false) !== true) {
            return [];
        }

        $breakdown = [];

        foreach ($request->taxes as $tax) {
            $parameter = match ($tax->type) {
                TaxType::Vat => 'tax-in-cents:vat',
            };

            $breakdown[$parameter] = $this->toCents($tax->amount, $request->currency);
        }

        return $breakdown;
    }

    /**
     * When the checkout stops taking a payment, as Wompi's `expiration-time`
     * expects it: ISO 8601 in UTC with milliseconds (`2023-06-09T20:28:50.000Z`).
     * Sent only when `checkout_expiration` is on — it changes what is signed,
     * so it is switched on once verified against the sandbox — and only for a
     * checkout that has an expiry.
     */
    private function expirationOf(CheckoutRequest $request): ?string
    {
        if ($request->expiresAt === null || ($this->config['checkout_expiration'] ?? false) !== true) {
            return null;
        }

        return CarbonImmutable::instance($request->expiresAt)->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * The event's checksum, once it is proven to be Wompi's: the values of the
     * properties the event lists — in its order, read from `data` — then the
     * timestamp, then the events secret, hashed with SHA-256. The
     * `X-Event-Checksum` header, when sent, must say the same.
     */
    private function verifiedChecksum(WebhookRequest $request): string
    {
        $payload = $request->payload;
        $properties = Arr::get($payload, 'signature.properties');
        $checksum = Arr::get($payload, 'signature.checksum');
        $timestamp = $payload['timestamp'] ?? null;
        $data = $payload['data'] ?? null;

        if (! is_string($checksum) || $checksum === '') {
            throw $this->invalidSignature('The Wompi event has no checksum.');
        }

        if (! is_array($properties) || $properties === [] || ! array_is_list($properties)) {
            throw $this->invalidSignature('The Wompi event does not say which properties it signs.');
        }

        if (! (is_int($timestamp) || (is_string($timestamp) && ctype_digit($timestamp)))) {
            throw $this->invalidSignature('The Wompi event has no timestamp.');
        }

        if (! is_array($data)) {
            throw $this->invalidSignature('The Wompi event has no data to verify.');
        }

        $signed = '';

        foreach ($properties as $property) {
            if (! is_string($property) || ! Arr::has($data, $property)) {
                throw $this->invalidSignature('The Wompi event signs a property it does not carry.');
            }

            $value = Arr::get($data, $property);

            if (! is_string($value) && ! is_int($value)) {
                throw $this->invalidSignature('The Wompi event signs a property that is not a plain value.');
            }

            $signed .= $value;
        }

        $expected = hash('sha256', $signed.$timestamp.$this->setting('events_secret'));
        $checksum = strtolower($checksum);

        if (! hash_equals($expected, $checksum)) {
            throw $this->invalidSignature('The Wompi event checksum does not match.');
        }

        $header = $request->header('X-Event-Checksum');

        if ($header !== null && ! hash_equals($checksum, strtolower($header))) {
            throw $this->invalidSignature('The Wompi event checksum header does not match its body.');
        }

        return $checksum;
    }

    private function invalidSignature(string $message): WompiException
    {
        return new WompiException($message, 'invalid_signature');
    }

    /**
     * A Wompi transaction as the application's payment report. Every field the
     * billing layer relies on must be there; nothing is guessed.
     *
     * @param  array<string, mixed>  $transaction
     * @param  array<string, string>  $metadata
     */
    private function paymentFrom(array $transaction, string $source, array $metadata = []): PaymentResponse
    {
        $id = $this->requiredString($transaction, 'id', $source);
        $reference = $this->requiredString($transaction, 'reference', $source);
        $currency = $this->requiredString($transaction, 'currency', $source);
        $status = $this->requiredString($transaction, 'status', $source);
        $amountInCents = $transaction['amount_in_cents'] ?? null;

        if (! is_int($amountInCents)) {
            throw new WompiException("Wompi transaction [{$id}] has no amount in cents.", 'invalid_response', ['source' => $source, 'reference' => $reference]);
        }

        $mapped = self::STATUSES[$status] ?? throw new WompiException("Wompi transaction [{$id}] has the unknown status [{$status}].", 'invalid_response', ['source' => $source, 'reference' => $reference]);

        return new PaymentResponse(
            provider: self::PROVIDER,
            paymentId: $id,
            reference: $reference,
            amount: $this->fromCents($amountInCents, $currency, $source),
            currency: $currency,
            status: $mapped,
            metadata: [
                ...$metadata,
                ...array_filter([
                    'status_message' => is_string($transaction['status_message'] ?? null) ? $transaction['status_message'] : null,
                    'payment_method_type' => is_string($transaction['payment_method_type'] ?? null) ? $transaction['payment_method_type'] : null,
                ], fn (?string $value): bool => $value !== null && $value !== ''),
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $transaction
     */
    private function requiredString(array $transaction, string $field, string $source): string
    {
        $value = $transaction[$field] ?? null;

        if (! is_string($value) || trim($value) === '') {
            throw new WompiException("Wompi answered [{$source}] without the transaction's [{$field}].", 'invalid_response', ['source' => $source]);
        }

        return $value;
    }

    /**
     * One authenticated read, with every way it can fail turned into a
     * `WompiException`. Reads are not retried: a caller that needs the answer
     * asks again, and a webhook brings it anyway.
     */
    /**
     * @param  array<string, string>  $query  Encoded by the HTTP client, so a value can never add a parameter.
     */
    private function get(string $path, string $endpoint, array $query = []): Response
    {
        $timeout = (int) ($this->config['timeout'] ?? self::DEFAULT_TIMEOUT);
        $timeout = $timeout > 0 ? $timeout : self::DEFAULT_TIMEOUT;

        try {
            $response = Http::baseUrl(rtrim($this->setting('api_url'), '/'))
                ->acceptJson()
                ->withToken($this->setting('private_key'))
                ->timeout($timeout)
                ->connectTimeout(min($timeout, 5))
                ->get($path, $query === [] ? null : $query);
        } catch (ConnectionException $exception) {
            $timedOut = str_contains($exception->getMessage(), 'cURL error 28') || str_contains(strtolower($exception->getMessage()), 'timed out');

            throw new WompiException(
                $timedOut ? "Wompi did not answer [{$endpoint}] within {$timeout} seconds." : "Wompi could not be reached for [{$endpoint}].",
                $timedOut ? 'timeout' : 'connection',
                ['endpoint' => $endpoint],
                $exception,
            );
        }

        if ($response->failed()) {
            $error = $this->errorOf($response);

            throw new WompiException(
                sprintf(
                    'Wompi %s [%s] with HTTP %d%s.',
                    $response->serverError() ? 'failed' : 'refused',
                    $endpoint,
                    $response->status(),
                    $error['type'] === null ? '' : " ({$error['type']}".($error['reason'] === null ? '' : ": {$error['reason']}").')',
                ),
                $response->serverError() ? 'server_error' : 'client_error',
                ['endpoint' => $endpoint, 'status' => $response->status(), 'error_type' => $error['type']],
            );
        }

        return $response;
    }

    /**
     * Wompi's error body is `{"error": {"type": …, "reason": …}}`; anything
     * else just has no detail to add.
     *
     * @return array{type: string|null, reason: string|null}
     */
    private function errorOf(Response $response): array
    {
        $body = json_decode($response->body(), true);
        $error = is_array($body) ? ($body['error'] ?? null) : null;

        return [
            'type' => is_array($error) && is_string($error['type'] ?? null) ? $error['type'] : null,
            'reason' => is_array($error) && is_string($error['reason'] ?? null) ? $error['reason'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response, string $endpoint): array
    {
        try {
            $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new WompiException("Wompi answered [{$endpoint}] with a body that is not JSON.", 'invalid_json', ['endpoint' => $endpoint, 'status' => $response->status()], $exception);
        }

        if (! is_array($body)) {
            throw new WompiException("Wompi answered [{$endpoint}] with JSON that is not an object.", 'invalid_json', ['endpoint' => $endpoint]);
        }

        /** @var array<string, mixed> $body */
        return $body;
    }

    /**
     * A setting this driver cannot work without. Only the name of a missing
     * one is ever mentioned, never a value.
     */
    private function setting(string $key): string
    {
        $value = $this->config[$key] ?? null;

        if (! is_string($value) || trim($value) === '') {
            throw new WompiException("Wompi [{$key}] is not configured.", 'configuration', ['setting' => $key]);
        }

        return $value;
    }
}
