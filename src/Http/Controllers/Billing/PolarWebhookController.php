<?php

namespace Midariadev\Multitenant\Http\Controllers\Billing;

use Midariadev\Multitenant\Actions\Billing\RecordBillingPaymentRefund;
use Midariadev\Multitenant\Actions\Billing\SettleBillingPayment;
use Midariadev\Multitenant\Billing\Data\WebhookRequest;
use Midariadev\Multitenant\Billing\Data\WebhookResult;
use Midariadev\Multitenant\Billing\Drivers\Polar\PolarException;
use Midariadev\Multitenant\Billing\Exceptions\BillingException;
use Midariadev\Multitenant\Billing\Facades\Billing;
use Midariadev\Multitenant\Models\BillingPayment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Where Polar delivers its events. With `WompiWebhookController`, the only
 * place outside a driver that knows a provider exists: it picks the driver,
 * and the driver verifies and translates the event. What follows is
 * provider-neutral, through the same `SettleBillingPayment` as every report.
 *
 * Polar retries anything but a 2xx up to ten times and disables the endpoint
 * after ten failed deliveries in a row, so a status that only asks for a
 * retry that cannot help would end up switching every payment's webhook off.
 * The status therefore says what a retry could change:
 *
 * - 2xx once the event is handled or deliberately ignored — and also when a
 *   genuine event is refused for good: it names a payment the application cannot
 *   apply it to, it is about a recurring product, or it is signed but cannot
 *   be read. Retrying would not change any of that, so it is logged, and
 *   reported when only a person can act on it (`accepted()`); the
 *   reconciliation still asks Polar about the payment;
 * - 403 when the signature does not hold: not Polar's delivery;
 * - 500 when the application failed — its configuration included — and a retry may
 *   succeed once that is fixed.
 *
 * The body never says more than that.
 */
class PolarWebhookController
{
    /**
     * How long an alert about a paid order the application has no payment for
     * silences the next about the same order: longer than Polar keeps
     * retrying, and than anybody would redeliver it from the dashboard.
     */
    private const UNKNOWN_PAID_ORDER_ALERT_DAYS = 30;

    public function store(Request $request, SettleBillingPayment $settle, RecordBillingPaymentRefund $recordRefund): JsonResponse
    {
        try {
            $result = Billing::driver('polar')->handleWebhook($this->webhookFrom($request));
        } catch (PolarException $exception) {
            return match ($exception->kind) {
                'invalid_signature' => $this->refused($exception, 403),
                'configuration' => $this->failed($exception),
                // Proven to be Polar's, and still unusable: a person looks.
                default => $this->accepted($exception, report: true),
            };
        } catch (Throwable $exception) {
            return $this->failed($exception);
        }

        if ($result->payment === null) {
            return $this->ok();
        }

        try {
            // Before settling: a refund is recorded, and worth a person's
            // attention, even when the report itself cannot be applied.
            $this->recordRefund($result, $recordRefund);

            $settle->handle($result->payment);
        } catch (BillingException $exception) {
            // A genuine event about a payment the application did not open, or one
            // that disagrees with it. Nothing changed, a retry would not
            // change that, and an approval refused was already reported by
            // the settlement — one the application has no payment for is reported here.
            $this->alertUnknownPaidOrder($result);

            return $this->accepted($exception, context: [
                'reference' => $result->payment->reference,
                'payment_id' => $result->payment->paymentId,
            ]);
        } catch (Throwable $exception) {
            return $this->failed($exception);
        }

        return $this->ok();
    }

    /**
     * The event exactly as Polar sent it: the raw body the signature is over
     * — never the parsed JSON, which the global `TrimStrings` and
     * `ConvertEmptyStringsToNull` middleware rewrite — and the three Standard
     * Webhooks headers.
     */
    private function webhookFrom(Request $request): WebhookRequest
    {
        $rawBody = (string) $request->getContent();
        $payload = json_decode($rawBody, true);

        /** @var array<string, mixed> $payload */
        $payload = is_array($payload) ? $payload : [];

        return new WebhookRequest(
            payload: $payload,
            headers: array_filter([
                'webhook-id' => $request->header('webhook-id'),
                'webhook-timestamp' => $request->header('webhook-timestamp'),
                'webhook-signature' => $request->header('webhook-signature'),
            ]),
            rawBody: $rawBody,
        );
    }

    /**
     * The approved refund policy: the business keeps its access until its period
     * ends. The refund is recorded on the payment (`RecordBillingPaymentRefund`
     * — nothing else about the payment, the subscription, its coverage or its
     * period changes) and a person is told, once per order and exact amount
     * (in the currency's minor units, so a refund under one peso counts): the
     * alert is written in the same transaction as the refund and sent once it
     * commits, so a redelivered or repeated event records nothing new and
     * raises nothing, and an alert that could not be sent is sent later
     * (`billing:deliver-alerts`). One in another currency than the payment's
     * records nothing and is alerted once. A smaller amount than recorded
     * records nothing and raises nothing here — an event can arrive after a
     * later one — and `billing:reconcile-refunds`, which reads the order as
     * it is now, alerts a refund Polar really reverted. An order the application has
     * no Polar payment for — another environment sharing the Polar
     * organization — is not news.
     */
    private function recordRefund(WebhookResult $result, RecordBillingPaymentRefund $recordRefund): void
    {
        $refundedMinor = $result->metadata['refunded_amount_minor'] ?? null;
        $refunded = $result->metadata['refunded_amount'] ?? 0;
        $payment = $result->payment;

        if (! is_int($refundedMinor) || $refundedMinor <= 0 || ! is_int($refunded) || $payment === null) {
            return;
        }

        $recordRefund->handle(
            $payment->provider,
            $payment->reference,
            $payment->paymentId,
            refundedMinor: $refundedMinor,
            refunded: $refunded,
            currency: $payment->currency,
            source: is_string($result->metadata['event'] ?? null) ? $result->metadata['event'] : null,
        );
    }

    /**
     * Polar took money for an order whose reference names no payment of
     * the application: nothing is activated — there is nothing to activate — but the
     * money is somebody's, so it is reported for a person to find and give
     * back. Once per order, whatever event or retry brings it again. Only
     * what identifies the order is said: no customer, no address.
     */
    private function alertUnknownPaidOrder(WebhookResult $result): void
    {
        $payment = $result->payment;

        if ($payment === null || ! $payment->isApproved() || BillingPayment::byReference($payment->reference) !== null) {
            return;
        }

        $claim = 'billing:polar-unknown-paid-order:'.hash('sha256', $payment->provider.'|'.$payment->paymentId);

        if (! Cache::add($claim, true, now()->addDays(self::UNKNOWN_PAID_ORDER_ALERT_DAYS))) {
            return;
        }

        Log::warning('Polar was paid for an order no billing payment of the application matches; nothing was activated and it may have to be refunded.', [
            'provider' => $payment->provider,
            'reference' => $payment->reference,
            'order_id' => $payment->paymentId,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'event' => $result->metadata['event'] ?? null,
            'webhook_id' => $result->eventId,
        ]);

        report(new BillingException("Polar was paid {$payment->amount} {$payment->currency} for order [{$payment->paymentId}] with reference [{$payment->reference}], which no billing payment of the application has. Nothing was activated. Find who paid it at Polar and refund it if it is not owed."));
    }

    private function ok(): JsonResponse
    {
        return response()->json(['status' => 'ok']);
    }

    /**
     * A genuine event refused for good: answered with a 2xx so Polar stops
     * retrying it — and does not disable the endpoint over it — but logged,
     * and reported when only a person can act on it.
     *
     * @param  array<string, string>  $context
     */
    private function accepted(BillingException $exception, bool $report = false, array $context = []): JsonResponse
    {
        Log::warning('A Polar webhook was received but not applied.', [
            'reason' => $exception->getMessage(),
            ...($exception instanceof PolarException ? $exception->context() : []),
            ...$context,
        ]);

        if ($report) {
            report($exception);
        }

        return response()->json(['status' => 'rejected'], 202);
    }

    private function refused(PolarException $exception, int $status): JsonResponse
    {
        Log::warning('A Polar webhook was refused.', [
            'reason' => $exception->getMessage(),
            ...$exception->context(),
        ]);

        return response()->json(['status' => 'rejected'], $status);
    }

    private function failed(Throwable $exception): JsonResponse
    {
        report($exception);

        return response()->json(['status' => 'error'], 500);
    }
}
