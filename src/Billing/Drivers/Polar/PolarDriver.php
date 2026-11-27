<?php

namespace Midariadev\Multitenant\Billing\Drivers\Polar;

use Midariadev\Multitenant\Billing\Contracts\BillingDriver;
use Midariadev\Multitenant\Billing\Contracts\ReconcilesRefunds;
use Midariadev\Multitenant\Billing\Data\CheckoutRequest;
use Midariadev\Multitenant\Billing\Data\CheckoutResponse;
use Midariadev\Multitenant\Billing\Data\PaymentResponse;
use Midariadev\Multitenant\Billing\Data\ProviderDispute;
use Midariadev\Multitenant\Billing\Data\ProviderDisputePage;
use Midariadev\Multitenant\Billing\Data\ProviderRefund;
use Midariadev\Multitenant\Billing\Data\ProviderRefundPage;
use Midariadev\Multitenant\Billing\Data\RefundedTransaction;
use Midariadev\Multitenant\Billing\Data\WebhookRequest;
use Midariadev\Multitenant\Billing\Data\WebhookResult;
use Midariadev\Multitenant\Billing\Enums\PaymentStatus;
use Midariadev\Multitenant\Billing\Enums\ProviderRefundStatus;
use Midariadev\Multitenant\Billing\Exceptions\BillingException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonException;
use Throwable;

/**
 * Polar, translated to the application's billing types and back.
 *
 * the application sells one period at a time — every checkout buys exactly one, and
 * the business pays the next one itself (`ActivateSubscription`). So Polar is
 * used the same way: through **one-time** products, never recurring ones.
 * Polar's own subscriptions renew on their own and would charge periods
 * the application never opened a payment for.
 *
 * - A checkout is `POST /v1/checkouts/` for the plan's product
 *   (`products.{plan}`), with an ad-hoc fixed price: the amount and currency
 *   are the payment row's, never the product's catalogue price, so the price
 *   charged is always the one the application recorded. Tax is included in it
 *   (`TAX_BEHAVIOR`), so what the customer pays — the order's
 *   `total_amount` — is that amount. Discount codes are off.
 * - the application's reference travels in the checkout's `metadata`, which Polar
 *   copies to the order it creates. The order is the payment: its id is the
 *   provider's id the application stores, read with `GET /v1/orders/{id}` or found by
 *   reference with `GET /v1/orders/?metadata[reference]=`.
 * - An event is trusted only once its Standard Webhooks signature matches
 *   (`webhook-id`, `webhook-timestamp`, `webhook-signature`) and its
 *   timestamp is recent. Only order events are about a payment; everything
 *   else, and any order the application did not open, is acknowledged and ignored.
 *
 * Every request and every event is pinned to `api_version` (`Polar-Version`
 * header; the webhook endpoint is created with the same version), because
 * Polar changes fields between versions.
 *
 * Everything Polar-shaped stays in this directory: amounts in cents, its
 * statuses, its signatures, its field names. The driver reports what Polar
 * says and nothing more — matching a report to a payment is the billing
 * layer's job.
 *
 * @see https://polar.sh/docs/features/checkout/session
 * @see https://polar.sh/docs/api-reference/2026-10/checkouts/create-checkout-session
 * @see https://polar.sh/docs/api-reference/2026-10/orders/get-order
 * @see https://polar.sh/docs/integrate/webhooks/delivery
 * @see https://polar.sh/docs/api-reference/versioning
 * @see https://polar.sh/docs/api-reference/2026-10/refunds/list-refunds
 * @see https://polar.sh/docs/api-reference/2026-10/disputes/list-disputes
 */
class PolarDriver implements BillingDriver, ReconcilesRefunds
{
    public const PROVIDER = 'polar';

    /**
     * The currencies the application charges through Polar, and how many of Polar's
     * cents make one unit. Plans are in Colombian pesos.
     */
    private const CENTS_PER_UNIT = ['COP' => 100];

    /**
     * The order statuses of API version 2026-10, in the application's terms.
     *
     * - `draft` and `pending` have not taken the money yet.
     * - `void`: the order was cancelled before it was paid.
     * - `refunded`: the money went back in full — whatever was bought with
     *   it must not be given. A payment the application already approved never moves
     *   back (`PaymentStatus::canTransitionTo`); the webhook raises the refund
     *   for a person instead.
     * - `partially_refunded` neither paid the price nor returned it: the
     *   payment is left Pending, where the stalled-payment report asks a
     *   person to decide.
     */
    private const STATUSES = [
        'draft' => PaymentStatus::Pending,
        'pending' => PaymentStatus::Pending,
        'paid' => PaymentStatus::Approved,
        'void' => PaymentStatus::Cancelled,
        'refunded' => PaymentStatus::Cancelled,
        'partially_refunded' => PaymentStatus::Pending,
    ];

    /**
     * The events whose `data` is an order. Any other event is acknowledged
     * and ignored.
     */
    private const ORDER_EVENTS = ['order.created', 'order.updated', 'order.paid', 'order.refunded'];

    /**
     * The only billing reason a one-time product's order has. The others are
     * Polar subscriptions renewing or changing, which the application never sells.
     */
    private const ONE_TIME_PURCHASE = 'purchase';

    /**
     * The price the application records is what the customer pays: tax is taken out
     * of it, not added on top, so the order's `total_amount` is the amount
     * the payment row holds.
     */
    private const TAX_BEHAVIOR = 'inclusive';

    /**
     * The checkout schema the application's request body is (a list of products), as
     * Polar names it in its validation errors.
     */
    private const CHECKOUT_SCHEMA = 'CheckoutProductsCreate';

    /** Open checkouts read per page, and pages read, before giving up. */
    private const REUSE_PAGE_SIZE = 100;

    private const REUSE_MAX_PAGES = 10;

    /** An open checkout with less time left than this is not handed out. */
    private const REUSE_MIN_MINUTES_LEFT = 15;

    private const DEFAULT_TIMEOUT = 15;

    /** Seconds a webhook's timestamp may be from now (Standard Webhooks). */
    private const DEFAULT_WEBHOOK_TOLERANCE = 300;

    /** How many orders one reference search reads; more is ambiguous anyway. */
    private const SEARCH_LIMIT = 10;

    /** The most items Polar returns in one page (`limit`). */
    private const MAX_PAGE_SIZE = 100;

    /**
     * @param  array<string, mixed>  $config  The `billing.drivers.polar` entry.
     */
    public function __construct(protected array $config = []) {}

    /**
     * The checkout of this payment attempt for this person: the session
     * already open for it when there is one (`openCheckoutFor()`), or a new
     * one. the application reuses an attempt across clicks and tabs, and every new
     * session for it is one more that could be paid.
     */
    public function createCheckout(CheckoutRequest $request): CheckoutResponse
    {
        // Polar is sent the price as tax-inclusive (`TAX_BEHAVIOR`) and works
        // taxes out itself: it has no way to be told the VAT the application charged,
        // so a checkout that carries one is refused before Polar is called.
        if ($request->taxes !== []) {
            throw new PolarException('Polar cannot be sent the taxes a checkout includes; it is not set up to charge them.', 'unsupported', ['reference' => $request->reference]);
        }

        $productId = $this->productFor($request);
        $amount = $this->toCents($request->amount, $request->currency);
        $currency = strtolower($request->currency);
        $customerKey = $this->customerKeyOf($request->customerEmail);

        $open = $this->openCheckoutFor($request, $productId, $amount, $currency, $customerKey);

        if ($open !== null) {
            return $open;
        }

        $endpoint = 'POST /checkouts/';

        $body = array_filter([
            'products' => [$productId],
            'prices' => [$productId => [[
                'amount_type' => 'fixed',
                'price_amount' => $amount,
                'price_currency' => $currency,
                'tax_behavior' => self::TAX_BEHAVIOR,
            ]]],
            'currency' => $currency,
            'metadata' => $this->checkoutMetadata($request, $customerKey),
            'customer_email' => $request->customerEmail,
            'success_url' => $request->redirectUrl,
            'allow_discount_codes' => false,
            'allow_trial' => false,
            'locale' => $this->optionalSetting('locale'),
        ], fn (mixed $value): bool => $value !== null);

        try {
            $response = $this->send(fn (PendingRequest $http): Response => $http->post('checkouts/', $body), $endpoint);
        } catch (PolarException $exception) {
            if (! isset($body['customer_email']) || ! $this->onlyRefusedTheEmail($exception)) {
                throw $exception;
            }

            // Polar checks that the address can receive mail; one it doubts
            // must not stop the business from paying. The customer types an
            // address on Polar's page instead: the payment is tied to
            // the application by its reference, never by the email.
            Log::info('Polar refused the customer email of a checkout; it is opened without one.', [
                'provider' => self::PROVIDER,
                'endpoint' => $endpoint,
                'reference' => $request->reference,
            ]);

            unset($body['customer_email']);
            $response = $this->send(fn (PendingRequest $http): Response => $http->post('checkouts/', $body), $endpoint);
        }

        return $this->checkoutResponseFrom($this->decode($response, $endpoint), $request, $endpoint);
    }

    /**
     * The session already open for exactly this attempt and this person, to
     * send them back to instead of opening another — or null when there is
     * none, which is only concluded after reading every page of the answer.
     *
     * `GET /v1/checkouts/` has no metadata filter (API 2026-10), so Polar is
     * asked for the plan's product in the open and confirmed states, and the
     * rest is checked here: the reference and the other attempt keys, the
     * person (`customer_key`), the product, the amount, the currency, the
     * URL, and enough time left. Statuses are repeated query parameters
     * (`status=open&status=confirmed`): checked against the sandbox on
     * 2026-10-15, the `status[0]=` form PHP builds is silently ignored — so
     * the status is checked here as well.
     *
     * A session of this attempt that is confirmed or succeeded is somebody
     * paying it right now: opening another is refused. Any error reading the
     * list fails the checkout instead of being taken for "none".
     *
     * @throws PolarException
     */
    private function openCheckoutFor(CheckoutRequest $request, string $productId, int $amount, string $currency, ?string $customerKey): ?CheckoutResponse
    {
        $endpoint = 'GET /checkouts/';
        $matches = [];

        for ($page = 1; ; $page++) {
            if ($page > self::REUSE_MAX_PAGES) {
                throw new PolarException("Polar has more open checkouts for the product than the application reads; [{$request->reference}] cannot be told apart from them.", 'invalid_response', ['endpoint' => $endpoint, 'reference' => $request->reference]);
            }

            $query = http_build_query(['product_id' => $productId, 'sorting' => '-created_at', 'limit' => self::REUSE_PAGE_SIZE, 'page' => $page], '', '&', PHP_QUERY_RFC3986)
                .'&status=open&status=confirmed';

            $body = $this->decode($this->send(fn (PendingRequest $http): Response => $http->get('checkouts/?'.$query), $endpoint), $endpoint);
            $sessions = $body['items'] ?? null;
            $lastPage = $body['pagination']['max_page'] ?? null;

            if (! is_array($sessions) || ! array_is_list($sessions) || ! is_int($lastPage)) {
                throw new PolarException("Polar answered [{$endpoint}] without a list of checkouts.", 'invalid_response', ['endpoint' => $endpoint]);
            }

            foreach ($sessions as $session) {
                if (! is_array($session)) {
                    throw new PolarException("Polar answered [{$endpoint}] with something that is not a checkout.", 'invalid_response', ['endpoint' => $endpoint]);
                }

                /** @var array<string, mixed> $session */
                if (! $this->isOfAttempt($session, $request)) {
                    continue;
                }

                $status = $session['status'] ?? null;

                if (in_array($status, ['confirmed', 'succeeded'], true)) {
                    throw new PolarException("A Polar checkout of [{$request->reference}] is already being paid; another is not opened.", 'in_progress', ['endpoint' => $endpoint, 'reference' => $request->reference, 'checkout_status' => $status]);
                }

                if ($this->isReusable($session, $productId, $amount, $currency, $customerKey)) {
                    $matches[] = $session;
                }
            }

            if ($page >= $lastPage) {
                break;
            }
        }

        if ($matches === []) {
            return null;
        }

        // Every match is exactly this attempt for this person; more than one
        // only exists if two were opened at once. The one open longest wins.
        usort($matches, fn (array $a, array $b): int => strcmp((string) $b['expires_at'], (string) $a['expires_at']));

        Log::info('An open Polar checkout was reused instead of opening another.', [
            'provider' => self::PROVIDER,
            'reference' => $request->reference,
            'open_checkouts' => count($matches),
        ]);

        return $this->checkoutResponseFrom($matches[0], $request, $endpoint);
    }

    /**
     * Whether a session was opened for this very attempt: its reference, and
     * every attempt key the request carries (payment, subscription, plan,
     * interval), are the same.
     *
     * @param  array<string, mixed>  $session
     */
    private function isOfAttempt(array $session, CheckoutRequest $request): bool
    {
        $metadata = $session['metadata'] ?? null;

        if (! is_array($metadata) || ($metadata['reference'] ?? null) !== $request->reference) {
            return false;
        }

        foreach (['payment_id', 'subscription_id', 'plan', 'interval'] as $key) {
            if (array_key_exists($key, $request->metadata) && ($metadata[$key] ?? null) !== $request->metadata[$key]) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether an open session of the attempt can be handed to this person:
     * opened for them, for the same product and price, with a URL, and with
     * at least `REUSE_MIN_MINUTES_LEFT` before it expires.
     *
     * @param  array<string, mixed>  $session
     */
    private function isReusable(array $session, string $productId, int $amount, string $currency, ?string $customerKey): bool
    {
        $metadata = (array) $session['metadata'];
        $price = $session['product_price'] ?? null;
        $expiresAt = $session['expires_at'] ?? null;
        $url = $session['url'] ?? null;

        if (($session['status'] ?? null) !== 'open'
            || ($metadata['customer_key'] ?? null) !== $customerKey
            || ($session['product_id'] ?? null) !== $productId
            || ($session['currency'] ?? null) !== $currency
            || ! is_array($price)
            || ($price['amount_type'] ?? null) !== 'fixed'
            || ($price['price_amount'] ?? null) !== $amount
            || ($price['price_currency'] ?? null) !== $currency
            || ! is_string($session['id'] ?? null) || $session['id'] === ''
            || ! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false
            || ! is_string($expiresAt)) {
            return false;
        }

        try {
            $expires = CarbonImmutable::parse($expiresAt);
        } catch (Throwable) {
            return false;
        }

        return $expires->greaterThan(now()->addMinutes(self::REUSE_MIN_MINUTES_LEFT));
    }

    /**
     * Who a checkout was opened for, without saying it: an HMAC of the
     * address under the application key, so Polar's metadata never carries
     * the email — which Polar may have dropped anyway (`createCheckout()`).
     * Null without an address.
     */
    private function customerKeyOf(?string $email): ?string
    {
        if ($email === null) {
            return null;
        }

        $key = config('app.key');

        if (! is_string($key) || $key === '') {
            throw new PolarException('The application key is not configured.', 'configuration', ['setting' => 'app.key']);
        }

        return substr(hash_hmac('sha256', mb_strtolower(trim($email)), $key), 0, 32);
    }

    /**
     * A checkout Polar answered with, once it is shown to be the request's.
     *
     * @param  array<string, mixed>  $checkout
     */
    private function checkoutResponseFrom(array $checkout, CheckoutRequest $request, string $endpoint): CheckoutResponse
    {
        $id = $checkout['id'] ?? null;
        $url = $checkout['url'] ?? null;

        if (! is_string($id) || $id === '' || ! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new PolarException("Polar answered [{$endpoint}] without a checkout to send the customer to.", 'invalid_response', ['endpoint' => $endpoint]);
        }

        if (! is_array($checkout['metadata'] ?? null) || ($checkout['metadata']['reference'] ?? null) !== $request->reference) {
            throw new PolarException("Polar answered [{$endpoint}] with a checkout that does not carry the reference it was given.", 'invalid_response', ['endpoint' => $endpoint, 'checkout_id' => $id]);
        }

        return CheckoutResponse::success(
            provider: self::PROVIDER,
            reference: $request->reference,
            checkoutUrl: $url,
            checkoutId: $id,
            metadata: array_filter([
                'expires_at' => is_string($checkout['expires_at'] ?? null) ? $checkout['expires_at'] : null,
            ], fn (?string $value): bool => $value !== null),
        );
    }

    /**
     * `GET /v1/orders/{id}`: the provider's id the application stores is the order's.
     */
    public function getPayment(string $paymentId): PaymentResponse
    {
        if (preg_match('/^[A-Za-z0-9-]{1,64}$/', $paymentId) !== 1) {
            throw new PolarException('A Polar order id is required.', 'invalid_response');
        }

        $endpoint = 'GET /orders/'.$paymentId;
        $order = $this->decode($this->send(fn (PendingRequest $http): Response => $http->get('orders/'.$paymentId), $endpoint), $endpoint);
        $payment = $this->paymentFromOrder($order, $endpoint);

        if ($payment === null) {
            throw new PolarException("Polar order [{$paymentId}] was not opened by the application.", 'invalid_response', ['endpoint' => $endpoint]);
        }

        if ($payment->paymentId !== $paymentId) {
            throw new PolarException("Polar answered [{$endpoint}] with order [{$payment->paymentId}].", 'invalid_response', ['endpoint' => $endpoint]);
        }

        return $payment;
    }

    /**
     * `GET /v1/orders/?metadata[reference]=` — the metadata filter Polar
     * documents for orders. The checkout copied the reference to the order,
     * so an order for it exists once the customer has paid, or is paying.
     *
     * An empty list is a plain "no such order": the customer has not paid,
     * or left the checkout. Every order in the list must carry exactly the
     * reference asked about, and they must all be the same order: two orders
     * for one reference — two checkouts of the same attempt, both paid — are
     * ambiguous, and neither is picked.
     */
    public function findPaymentByReference(string $reference): ?PaymentResponse
    {
        if (trim($reference) === '') {
            throw new PolarException('A reference is required to look a Polar order up.', 'invalid_response');
        }

        $endpoint = 'GET /orders/?metadata[reference]='.$reference;
        $body = $this->decode($this->send(fn (PendingRequest $http): Response => $http->get('orders/', [
            'metadata' => ['reference' => $reference],
            'limit' => self::SEARCH_LIMIT,
        ]), $endpoint), $endpoint);

        $orders = $body['items'] ?? null;

        if (! is_array($orders) || ! array_is_list($orders)) {
            throw new PolarException("Polar answered [{$endpoint}] without a list of orders.", 'invalid_response', ['endpoint' => $endpoint]);
        }

        $total = $body['pagination']['total_count'] ?? null;

        if (is_int($total) && $total > count($orders)) {
            throw new PolarException("Polar answered [{$endpoint}] with {$total} orders for one reference.", 'invalid_response', ['endpoint' => $endpoint, 'orders' => $total]);
        }

        /** @var array<string, PaymentResponse> $payments */
        $payments = [];

        foreach ($orders as $order) {
            if (! is_array($order)) {
                throw new PolarException("Polar answered [{$endpoint}] with something that is not an order.", 'invalid_response', ['endpoint' => $endpoint]);
            }

            /** @var array<string, mixed> $order */
            $payment = $this->paymentFromOrder($order, $endpoint);

            if ($payment === null || $payment->reference !== $reference) {
                throw new PolarException("Polar answered [{$endpoint}] with an order of another reference.", 'invalid_response', ['endpoint' => $endpoint]);
            }

            $payments[$payment->paymentId] = $payment;
        }

        if (count($payments) > 1) {
            throw new PolarException("Polar answered [{$endpoint}] with ".count($payments).' different orders for one reference.', 'invalid_response', ['endpoint' => $endpoint, 'orders' => count($payments)]);
        }

        return array_values($payments)[0] ?? null;
    }

    /**
     * Only order events are about a payment, and only for orders the application
     * opened (their metadata carries its reference). Any other genuine event —
     * a checkout, a customer, a subscription, a refund object, an event type
     * Polar adds later — is acknowledged and ignored. An event whose signature
     * does not match is never either: it is refused.
     */
    public function handleWebhook(WebhookRequest $request): WebhookResult
    {
        $eventId = $this->verifiedEventId($request);
        $event = $this->decodeEvent($request->rawBody);
        $type = $event['type'];

        $version = $event['api_version'] ?? null;

        if ($version !== $this->setting('api_version')) {
            // The endpoint was created with another version than the one
            // these fields are read for: the application's configuration to fix.
            throw new PolarException('The Polar event was sent for API version ['.(is_string($version) ? $version : 'none').'], not ['.$this->setting('api_version').'].', 'configuration', ['event' => $type]);
        }

        if (! in_array($type, self::ORDER_EVENTS, true)) {
            return WebhookResult::ignored(self::PROVIDER, $eventId, ['event' => $type]);
        }

        $order = $event['data'] ?? null;

        if (! is_array($order)) {
            throw new PolarException('The Polar event carries no order.', 'invalid_response', ['event' => $type]);
        }

        /** @var array<string, mixed> $order */
        $payment = $this->paymentFromOrder($order, 'event '.$type, ['event' => $type]);

        if ($payment === null) {
            return WebhookResult::ignored(self::PROVIDER, $eventId, ['event' => $type, 'reason' => 'not_opened_by_multitenant']);
        }

        $refundedCents = $this->refundedCentsOf($order, 'event '.$type);

        return WebhookResult::forPayment(self::PROVIDER, $payment, $eventId, array_filter([
            'event' => $type,
            'order_id' => $payment->paymentId,
            'refunded_amount' => $refundedCents === null ? null : intdiv($refundedCents, self::CENTS_PER_UNIT[$payment->currency] ?? 100),
            'refunded_amount_minor' => $refundedCents,
        ], fn (mixed $value): bool => $value !== null && $value !== 0));
    }

    /**
     * The webhook's id, once the event is proven to be Polar's: the
     * signature in `webhook-signature` is an HMAC-SHA256 of
     * `{webhook-id}.{webhook-timestamp}.{body}`, and the timestamp is within
     * the tolerance of now, so an old delivery cannot be replayed.
     *
     * Polar signs with one of two keys depending on when the secret was made
     * (Standard Webhooks from 8 September 2026, Polar HMAC before): both are
     * tried, as Polar's own SDKs do (`webhookKeys()`).
     */
    private function verifiedEventId(WebhookRequest $request): string
    {
        $id = $request->header('webhook-id');
        $timestamp = $request->header('webhook-timestamp');
        $signatures = $request->header('webhook-signature');

        if ($id === null || $id === '' || str_contains($id, '.') || strlen($id) > 255) {
            throw $this->invalidSignature('The Polar event has no usable webhook-id.');
        }

        if ($timestamp === null || ! ctype_digit($timestamp)) {
            throw $this->invalidSignature('The Polar event has no timestamp.');
        }

        if ($signatures === null || trim($signatures) === '') {
            throw $this->invalidSignature('The Polar event is not signed.');
        }

        $tolerance = (int) ($this->config['webhook_tolerance'] ?? self::DEFAULT_WEBHOOK_TOLERANCE);
        $tolerance = $tolerance > 0 ? $tolerance : self::DEFAULT_WEBHOOK_TOLERANCE;

        if (abs(now()->getTimestamp() - (int) $timestamp) > $tolerance) {
            throw $this->invalidSignature('The Polar event timestamp is too far from now.');
        }

        $signed = $id.'.'.$timestamp.'.'.$request->rawBody;
        $expected = array_map(
            fn (string $key): string => base64_encode(hash_hmac('sha256', $signed, $key, true)),
            $this->webhookKeys(),
        );

        foreach (preg_split('/\s+/', trim($signatures)) ?: [] as $signature) {
            [$scheme, $value] = array_pad(explode(',', $signature, 2), 2, '');

            if ($scheme !== 'v1' || $value === '') {
                continue;
            }

            foreach ($expected as $candidate) {
                if (hash_equals($candidate, $value)) {
                    return $id;
                }
            }
        }

        throw $this->invalidSignature('The Polar event signature does not match.');
    }

    /**
     * The HMAC keys the webhook secret stands for. Standard Webhooks: the
     * base64 after `whsec_`, decoded. Polar HMAC (secrets made before
     * 8 September 2026): the secret string itself, as UTF-8 bytes.
     *
     * @return list<string>
     */
    private function webhookKeys(): array
    {
        $secret = $this->setting('webhook_secret');
        $keys = [$secret];
        $encoded = str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret;
        $decoded = base64_decode($encoded, true);

        if ($decoded !== false && $decoded !== '') {
            array_unshift($keys, $decoded);
        }

        return $keys;
    }

    private function invalidSignature(string $message): PolarException
    {
        return new PolarException($message, 'invalid_signature');
    }

    /**
     * The verified body as an event: an object with a `type`. Decoded from
     * the raw body the signature was checked over, never from a cleaned copy.
     *
     * @return array{type: string, api_version?: mixed, data?: mixed}
     */
    private function decodeEvent(string $rawBody): array
    {
        try {
            $event = json_decode($rawBody, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new PolarException('The Polar event is not JSON.', 'invalid_json', [], $exception);
        }

        if (! is_array($event) || ! is_string($event['type'] ?? null) || $event['type'] === '') {
            throw new PolarException('The Polar event has no type.', 'invalid_response');
        }

        /** @var array{type: string, api_version?: mixed, data?: mixed} $event */
        return $event;
    }

    /**
     * A Polar order as the application's payment report, or null when the application did not
     * open it: an order without the application's reference in its metadata belongs to
     * something else sold by the same Polar organization. An order the application did
     * open must carry every field the billing layer relies on; nothing is
     * guessed.
     *
     * @param  array<string, mixed>  $order
     * @param  array<string, string>  $metadata
     */
    private function paymentFromOrder(array $order, string $source, array $metadata = []): ?PaymentResponse
    {
        $orderMetadata = $order['metadata'] ?? null;
        $reference = is_array($orderMetadata) ? ($orderMetadata['reference'] ?? null) : null;

        if (! is_string($reference) || trim($reference) === '') {
            return null;
        }

        $id = $this->requiredString($order, 'id', $source);
        $status = $this->requiredString($order, 'status', $source);
        $currency = strtoupper($this->requiredString($order, 'currency', $source));
        $billingReason = $this->requiredString($order, 'billing_reason', $source);
        $total = $order['total_amount'] ?? null;

        if ($billingReason !== self::ONE_TIME_PURCHASE) {
            // the application's reference on a subscription order: the product behind
            // the plan is recurring. Not something to settle — a person has to
            // look at the product and at what was charged.
            throw new PolarException("Polar order [{$id}] of [{$reference}] is a [{$billingReason}], not a one-time purchase.", 'unsupported', ['source' => $source, 'reference' => $reference, 'order_id' => $id]);
        }

        if (! is_int($total)) {
            throw new PolarException("Polar order [{$id}] has no total amount.", 'invalid_response', ['source' => $source, 'reference' => $reference]);
        }

        $mapped = self::STATUSES[$status] ?? throw new PolarException("Polar order [{$id}] has the unknown status [{$status}].", 'invalid_response', ['source' => $source, 'reference' => $reference]);

        if ($mapped === PaymentStatus::Approved && ($order['paid'] ?? null) !== true) {
            throw new PolarException("Polar order [{$id}] is [{$status}] but not paid.", 'invalid_response', ['source' => $source, 'reference' => $reference]);
        }

        return new PaymentResponse(
            provider: self::PROVIDER,
            paymentId: $id,
            reference: $reference,
            amount: $this->fromCents($total, $currency, $source),
            currency: $currency,
            status: $mapped,
            metadata: [...$metadata, 'order_status' => $status],
        );
    }

    /**
     * Polar is asked about refunds only where it is set up: without its API
     * address, token and version there is nothing to reconcile.
     */
    public function canReconcileRefunds(): bool
    {
        return $this->optionalSetting('api_url') !== null
            && $this->optionalSetting('access_token') !== null
            && $this->optionalSetting('api_version') !== null;
    }

    /**
     * `GET /v1/refunds/?sorting=-created_at` — newest first. The order is
     * checked rather than trusted: a page that is not newest first is not an
     * answer, because the reconciliation stops reading at the first refund
     * older than its window.
     */
    public function refundsPage(int $page, int $perPage): ProviderRefundPage
    {
        $endpoint = 'GET /refunds/?page='.$page;
        $body = $this->decode($this->send(fn (PendingRequest $http): Response => $http->get('refunds/', [
            'page' => max(1, $page),
            'limit' => max(1, min(self::MAX_PAGE_SIZE, $perPage)),
            'sorting' => '-created_at',
        ]), $endpoint), $endpoint);

        $refunds = array_map(fn (array $refund): ProviderRefund => $this->refundFrom($refund, $endpoint), $this->itemsOf($body, $endpoint));

        foreach ($refunds as $index => $refund) {
            if ($index > 0 && $refund->createdAt->greaterThan($refunds[$index - 1]->createdAt)) {
                throw new PolarException("Polar answered [{$endpoint}] with refunds that are not newest first.", 'invalid_response', ['endpoint' => $endpoint]);
            }
        }

        return new ProviderRefundPage($refunds, max(1, $page), $this->lastPageOf($body, $endpoint));
    }

    /**
     * `GET /v1/refunds/?order_id=` — all of them, or an error: an order with
     * more refunds than one page holds is not summed from a part.
     */
    public function refundsOfTransaction(string $transactionId): array
    {
        $this->guardOrderId($transactionId);

        $endpoint = 'GET /refunds/?order_id='.$transactionId;
        $body = $this->decode($this->send(fn (PendingRequest $http): Response => $http->get('refunds/', [
            'order_id' => $transactionId,
            'limit' => self::MAX_PAGE_SIZE,
        ]), $endpoint), $endpoint);

        $items = $this->itemsOf($body, $endpoint);
        $total = $body['pagination']['total_count'] ?? null;

        if (! is_int($total) || $total !== count($items)) {
            throw new PolarException("Polar answered [{$endpoint}] with ".count($items).' of '.(is_int($total) ? $total : 'an unknown number of').' refunds.', 'invalid_response', ['endpoint' => $endpoint]);
        }

        $refunds = array_map(fn (array $refund): ProviderRefund => $this->refundFrom($refund, $endpoint), $items);

        foreach ($refunds as $refund) {
            if ($refund->transactionId !== $transactionId) {
                throw new PolarException("Polar answered [{$endpoint}] with a refund of another order.", 'invalid_response', ['endpoint' => $endpoint]);
            }
        }

        return $refunds;
    }

    /**
     * `GET /v1/orders/{id}`, read for its refunded amounts: the net and the
     * tax given back so far, in cents, each within what the order charged.
     * An order without the application's reference is another environment's, and is
     * answered with no reference rather than refused.
     */
    public function refundedTransaction(string $transactionId): RefundedTransaction
    {
        $this->guardOrderId($transactionId);

        $endpoint = 'GET /orders/'.$transactionId;
        $order = $this->decode($this->send(fn (PendingRequest $http): Response => $http->get('orders/'.$transactionId), $endpoint), $endpoint);

        $id = $this->requiredString($order, 'id', $endpoint);

        if ($id !== $transactionId) {
            throw new PolarException("Polar answered [{$endpoint}] with order [{$id}].", 'invalid_response', ['endpoint' => $endpoint]);
        }

        $metadata = $order['metadata'] ?? null;
        $reference = is_array($metadata) && is_string($metadata['reference'] ?? null) && trim($metadata['reference']) !== '' ? $metadata['reference'] : null;
        $billingReason = $this->requiredString($order, 'billing_reason', $endpoint);

        if ($reference !== null && $billingReason !== self::ONE_TIME_PURCHASE) {
            throw new PolarException("Polar order [{$id}] of [{$reference}] is a [{$billingReason}], not a one-time purchase.", 'unsupported', ['endpoint' => $endpoint, 'reference' => $reference, 'order_id' => $id]);
        }

        $net = $order['refunded_amount'] ?? null;
        $tax = $order['refunded_tax_amount'] ?? null;
        $netCharged = $order['net_amount'] ?? null;
        $taxCharged = $order['tax_amount'] ?? null;
        $balance = $order['applied_balance_amount'] ?? 0;

        if (! is_int($net) || ! is_int($tax) || ! is_int($netCharged) || ! is_int($taxCharged) || ! is_int($balance)
            || $net < 0 || $tax < 0 || $net > PHP_INT_MAX - $tax
            || $net > $netCharged + max(0, $balance) || $tax > $taxCharged) {
            throw new PolarException("Polar order [{$id}] has no usable refunded amount.", 'invalid_response', ['endpoint' => $endpoint]);
        }

        return new RefundedTransaction(
            provider: self::PROVIDER,
            transactionId: $id,
            reference: $reference,
            currency: $this->requiredString($order, 'currency', $endpoint),
            refundedMinor: $net,
            refundedTaxMinor: $tax,
            status: $this->requiredString($order, 'status', $endpoint),
        );
    }

    /**
     * `GET /v1/disputes/`. Polar sends no webhook for a dispute, so this is
     * the only way the application hears of one.
     */
    public function disputesPage(int $page, int $perPage): ProviderDisputePage
    {
        $endpoint = 'GET /disputes/?page='.$page;
        $body = $this->decode($this->send(fn (PendingRequest $http): Response => $http->get('disputes/', [
            'page' => max(1, $page),
            'limit' => max(1, min(self::MAX_PAGE_SIZE, $perPage)),
        ]), $endpoint), $endpoint);

        $disputes = array_map(function (array $dispute) use ($endpoint): ProviderDispute {
            $amount = $dispute['amount'] ?? null;
            $currency = $dispute['currency'] ?? null;

            return new ProviderDispute(
                id: $this->requiredString($dispute, 'id', $endpoint),
                transactionId: $this->requiredString($dispute, 'order_id', $endpoint),
                status: $this->requiredString($dispute, 'status', $endpoint),
                amountMinor: is_int($amount) && $amount >= 0 ? $amount : null,
                currency: is_string($currency) && $currency !== '' ? strtoupper($currency) : null,
            );
        }, $this->itemsOf($body, $endpoint));

        return new ProviderDisputePage($disputes, max(1, $page), $this->lastPageOf($body, $endpoint));
    }

    public function isUnauthorized(BillingException $exception): bool
    {
        return $exception instanceof PolarException && in_array($exception->details['status'] ?? null, [401, 403], true);
    }

    public function isRateLimited(BillingException $exception): bool
    {
        return $exception instanceof PolarException && ($exception->details['status'] ?? null) === 429;
    }

    public function retryAfterSeconds(BillingException $exception): ?int
    {
        $seconds = $exception instanceof PolarException ? ($exception->details['retry_after'] ?? null) : null;

        return is_int($seconds) ? $seconds : null;
    }

    /**
     * @param  array<string, mixed>  $refund
     */
    private function refundFrom(array $refund, string $endpoint): ProviderRefund
    {
        $amount = $refund['amount'] ?? null;
        $tax = $refund['tax_amount'] ?? null;
        $status = ProviderRefundStatus::tryFrom((string) ($refund['status'] ?? ''));
        $dispute = $refund['dispute'] ?? null;

        if (! is_int($amount) || ! is_int($tax) || $amount < 0 || $tax < 0 || $amount > PHP_INT_MAX - $tax || $status === null) {
            throw new PolarException("Polar answered [{$endpoint}] with a refund whose amount or status cannot be used.", 'invalid_response', ['endpoint' => $endpoint]);
        }

        $disputeId = match (true) {
            $dispute === null => null,
            is_array($dispute) && is_string($dispute['id'] ?? null) && $dispute['id'] !== '' => $dispute['id'],
            default => throw new PolarException("Polar answered [{$endpoint}] with a refund whose dispute cannot be read.", 'invalid_response', ['endpoint' => $endpoint]),
        };

        return new ProviderRefund(
            id: $this->requiredString($refund, 'id', $endpoint),
            transactionId: $this->requiredString($refund, 'order_id', $endpoint),
            status: $status,
            amountMinor: $amount,
            taxMinor: $tax,
            currency: $this->requiredString($refund, 'currency', $endpoint),
            createdAt: $this->timestampOf($refund, 'created_at', $endpoint),
            modifiedAt: is_string($refund['modified_at'] ?? null) ? $this->timestampOf($refund, 'modified_at', $endpoint) : null,
            disputeId: $disputeId,
        );
    }

    /**
     * @param  array<string, mixed>  $body
     * @return list<array<string, mixed>>
     */
    private function itemsOf(array $body, string $endpoint): array
    {
        $items = $body['items'] ?? null;

        if (! is_array($items) || ! array_is_list($items)) {
            throw new PolarException("Polar answered [{$endpoint}] without a list.", 'invalid_response', ['endpoint' => $endpoint]);
        }

        foreach ($items as $item) {
            if (! is_array($item) || array_is_list($item)) {
                throw new PolarException("Polar answered [{$endpoint}] with an item that is not an object.", 'invalid_response', ['endpoint' => $endpoint]);
            }
        }

        /** @var list<array<string, mixed>> $items */
        return $items;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function lastPageOf(array $body, string $endpoint): int
    {
        $lastPage = $body['pagination']['max_page'] ?? null;

        if (! is_int($lastPage) || $lastPage < 0) {
            throw new PolarException("Polar answered [{$endpoint}] without its pagination.", 'invalid_response', ['endpoint' => $endpoint]);
        }

        return max(1, $lastPage);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function timestampOf(array $item, string $field, string $endpoint): CarbonImmutable
    {
        $value = $this->requiredString($item, $field, $endpoint);

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable $exception) {
            throw new PolarException("Polar answered [{$endpoint}] with a [{$field}] that is not a date.", 'invalid_response', ['endpoint' => $endpoint], $exception);
        }
    }

    private function guardOrderId(string $orderId): void
    {
        if (preg_match('/^[A-Za-z0-9-]{1,64}$/', $orderId) !== 1) {
            throw new PolarException('A Polar order id is required.', 'invalid_response');
        }
    }

    /**
     * What the order says was given back so far, in Polar's cents exactly, or
     * null when nothing was. Polar refunds the net amount plus its tax. Kept
     * in cents: a refund is whatever amount a person typed at Polar, so it
     * need not be a whole number of pesos the way a price is.
     *
     * @param  array<string, mixed>  $order
     */
    private function refundedCentsOf(array $order, string $source): ?int
    {
        $net = $order['refunded_amount'] ?? 0;
        $tax = $order['refunded_tax_amount'] ?? 0;

        if (! is_int($net) || ! is_int($tax) || $net < 0 || $tax < 0 || $net > PHP_INT_MAX - $tax) {
            throw new PolarException('The Polar order has no usable refunded amount.', 'invalid_response', ['source' => $source]);
        }

        $cents = $net + $tax;

        return $cents === 0 ? null : $cents;
    }

    /**
     * A 422 that rejects the customer's email and nothing else.
     */
    private function onlyRefusedTheEmail(PolarException $exception): bool
    {
        return ($exception->details['status'] ?? null) === 422
            && is_string($exception->details['rejected_fields'] ?? null)
            && preg_match('/^customer_email:[A-Za-z0-9_.]+$/', $exception->details['rejected_fields']) === 1;
    }

    /**
     * The Polar product that stands for the checkout's plan
     * (`products.{plan}`): a one-time product, priced at checkout.
     */
    private function productFor(CheckoutRequest $request): string
    {
        $plan = $request->metadata['plan'] ?? null;

        if (! is_string($plan) || $plan === '') {
            throw new PolarException('A Polar checkout needs the plan it is for.', 'configuration', ['setting' => 'products']);
        }

        $products = $this->config['products'] ?? [];
        $product = is_array($products) ? ($products[$plan] ?? null) : null;

        if (! is_string($product) || trim($product) === '') {
            throw new PolarException("Polar has no product configured for plan [{$plan}].", 'configuration', ['setting' => 'products', 'plan' => $plan]);
        }

        return $product;
    }

    /**
     * What the checkout carries for Polar to copy to its order: the
     * request's scalar metadata, and the application's reference last, so nothing can
     * replace it. Polar takes up to 50 keys of at most 40 characters, and
     * string values of at most 500.
     *
     * @return array<string, string|int|float|bool>
     */
    private function checkoutMetadata(CheckoutRequest $request, ?string $customerKey): array
    {
        $metadata = [];

        foreach ($request->metadata as $key => $value) {
            if (strlen($key) > 40 || ! (is_int($value) || is_float($value) || is_bool($value) || (is_string($value) && $value !== '' && mb_strlen($value) <= 500))) {
                continue;
            }

            $metadata[$key] = $value;
        }

        unset($metadata['reference'], $metadata['customer_key']);

        return [
            ...array_slice($metadata, 0, 48, true),
            ...($customerKey === null ? [] : ['customer_key' => $customerKey]),
            'reference' => $request->reference,
        ];
    }

    /**
     * Whole units to Polar's cents, in integers all the way.
     */
    private function toCents(int $amount, string $currency): int
    {
        $centsPerUnit = self::CENTS_PER_UNIT[$currency] ?? throw new PolarException("the application does not charge in [{$currency}] through Polar.", 'unsupported', ['currency' => $currency]);

        if ($amount <= 0) {
            throw new PolarException("A Polar amount must be positive, [{$amount}] given.", 'unsupported');
        }

        if ($amount > intdiv(PHP_INT_MAX, $centsPerUnit)) {
            throw new PolarException("The amount [{$amount}] is too large to express in cents.", 'unsupported');
        }

        return $amount * $centsPerUnit;
    }

    /**
     * Polar's cents back to whole units. Anything but an exact number of
     * units is not a price the application asked for, so it is not taken as one.
     */
    private function fromCents(int $amountInCents, string $currency, string $source): int
    {
        $centsPerUnit = self::CENTS_PER_UNIT[$currency] ?? throw new PolarException("Polar reported [{$currency}], which the application does not charge in.", 'invalid_response', ['source' => $source, 'currency' => $currency]);

        if ($amountInCents < 0 || $amountInCents % $centsPerUnit !== 0) {
            throw new PolarException("Polar reported [{$amountInCents}] cents of {$currency}, which is not a whole amount.", 'invalid_response', ['source' => $source]);
        }

        return intdiv($amountInCents, $centsPerUnit);
    }

    /**
     * @param  array<string, mixed>  $order
     */
    private function requiredString(array $order, string $field, string $source): string
    {
        $value = $order[$field] ?? null;

        if (! is_string($value) || trim($value) === '') {
            throw new PolarException("Polar answered [{$source}] without the order's [{$field}].", 'invalid_response', ['source' => $source]);
        }

        return $value;
    }

    /**
     * One authenticated call, pinned to the API version, with every way it
     * can fail turned into a `PolarException`. Calls are not retried: a
     * caller that needs the answer asks again, and a webhook brings it anyway.
     *
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call, string $endpoint): Response
    {
        $timeout = (int) ($this->config['timeout'] ?? self::DEFAULT_TIMEOUT);
        $timeout = $timeout > 0 ? $timeout : self::DEFAULT_TIMEOUT;

        $http = Http::baseUrl(rtrim($this->setting('api_url'), '/').'/')
            ->acceptJson()
            ->asJson()
            ->withToken($this->setting('access_token'))
            ->withHeaders(['Polar-Version' => $this->setting('api_version')])
            ->timeout($timeout)
            ->connectTimeout(min($timeout, 5));

        try {
            $response = $call($http);
        } catch (ConnectionException $exception) {
            $timedOut = str_contains($exception->getMessage(), 'cURL error 28') || str_contains(strtolower($exception->getMessage()), 'timed out');

            throw new PolarException(
                $timedOut ? "Polar did not answer [{$endpoint}] within {$timeout} seconds." : "Polar could not be reached for [{$endpoint}].",
                $timedOut ? 'timeout' : 'connection',
                ['endpoint' => $endpoint],
                $exception,
            );
        }

        if ($response->failed()) {
            $error = $this->errorOf($response);
            $rejected = $this->rejectedFieldsOf($response);

            throw new PolarException(
                sprintf(
                    'Polar %s [%s] with HTTP %d%s%s.',
                    $response->serverError() ? 'failed' : 'refused',
                    $endpoint,
                    $response->status(),
                    $error === null ? '' : " ({$error})",
                    $rejected === [] ? '' : ' on ['.implode(', ', array_keys($rejected)).']',
                ),
                $response->serverError() ? 'server_error' : 'client_error',
                [
                    'endpoint' => $endpoint,
                    'status' => $response->status(),
                    'retry_after' => $response->status() === 429 && ctype_digit(trim($response->header('Retry-After'))) ? (int) trim($response->header('Retry-After')) : null,
                    'error_type' => $error,
                    'rejected_fields' => $rejected === [] ? null : implode(',', array_map(
                        fn (string $field, string $type): string => "{$field}:{$type}",
                        array_keys($rejected),
                        $rejected,
                    )),
                ],
            );
        }

        return $response;
    }

    /**
     * The name of Polar's error (`{"error": "ResourceNotFound", "detail": …}`),
     * when it gives one, or the type of its first validation error. Never the
     * detail itself: a validation error can echo what was sent, an email
     * included.
     */
    private function errorOf(Response $response): ?string
    {
        $body = json_decode($response->body(), true);

        if (! is_array($body)) {
            return null;
        }

        if (is_string($body['error'] ?? null) && preg_match('/^[A-Za-z_]{1,64}$/', $body['error']) === 1) {
            return $body['error'];
        }

        $first = is_array($body['detail'] ?? null) ? ($body['detail'][0] ?? null) : null;
        $type = is_array($first) ? ($first['type'] ?? null) : null;

        return is_string($type) && preg_match('/^[A-Za-z_.]{1,64}$/', $type) === 1 ? $type : null;
    }

    /**
     * The fields a 422 names, with the type of each error
     * (`customer_email => value_error`) — never the message or the input,
     * which can echo what was sent.
     *
     * The request body is a union of checkout schemas, and Polar reports the
     * errors of every member it tried. Only the member the application sends
     * (`CheckoutProductsCreate`) is meant, when Polar names it: the others'
     * "missing `product_id`" is noise.
     *
     * @return array<string, string>
     */
    private function rejectedFieldsOf(Response $response): array
    {
        $details = json_decode($response->body(), true)['detail'] ?? null;

        if (! is_array($details) || ! array_is_list($details)) {
            return [];
        }

        $errors = array_values(array_filter($details, fn (mixed $detail): bool => is_array($detail) && is_array($detail['loc'] ?? null) && $detail['loc'] !== []));
        $ours = array_values(array_filter($errors, fn (array $detail): bool => array_filter($detail['loc'], fn (mixed $part): bool => is_string($part) && str_contains($part, self::CHECKOUT_SCHEMA)) !== []));

        $rejected = [];

        foreach ($ours === [] ? $errors : $ours as $detail) {
            $field = end($detail['loc']);
            $type = $detail['type'] ?? null;

            if (is_string($field) && preg_match('/^[A-Za-z0-9_]{1,64}$/', $field) === 1) {
                $rejected[$field] = is_string($type) && preg_match('/^[A-Za-z0-9_.]{1,64}$/', $type) === 1 ? $type : 'invalid';
            }
        }

        return $rejected;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response, string $endpoint): array
    {
        try {
            $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new PolarException("Polar answered [{$endpoint}] with a body that is not JSON.", 'invalid_json', ['endpoint' => $endpoint, 'status' => $response->status()], $exception);
        }

        if (! is_array($body) || array_is_list($body)) {
            throw new PolarException("Polar answered [{$endpoint}] with JSON that is not an object.", 'invalid_json', ['endpoint' => $endpoint]);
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
            throw new PolarException("Polar [{$key}] is not configured.", 'configuration', ['setting' => $key]);
        }

        return $value;
    }

    private function optionalSetting(string $key): ?string
    {
        $value = $this->config[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
