<?php

namespace Midariadev\Multitenant\Http\Controllers\Billing;

use Midariadev\Multitenant\Actions\Billing\SettleBillingPayment;
use Midariadev\Multitenant\Billing\Data\WebhookRequest;
use Midariadev\Multitenant\Billing\Drivers\Wompi\WompiException;
use Midariadev\Multitenant\Billing\Exceptions\BillingException;
use Midariadev\Multitenant\Billing\Facades\Billing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Where Wompi delivers its events. The only place outside the driver that
 * knows Wompi exists: it picks the driver, and the driver verifies and
 * translates the event. What follows is provider-neutral.
 *
 * Wompi retries anything but a 200 (after 30 minutes, 3 hours and 24 hours),
 * so the status says what a retry could change: 200 once the event is
 * handled or deliberately ignored, 4xx when the event itself is refused, 500
 * when the application failed and a retry may succeed. The body never says more than
 * that.
 */
class WompiWebhookController
{
    public function store(Request $request, SettleBillingPayment $settle): JsonResponse
    {
        try {
            $result = Billing::driver('wompi')->handleWebhook($this->webhookFrom($request));
        } catch (WompiException $exception) {
            return $exception->kind === 'configuration'
                ? $this->failed($exception)
                : $this->refused($exception, $exception->kind === 'invalid_signature' ? 401 : 400);
        } catch (BillingException $exception) {
            return $this->refused($exception, 400);
        } catch (Throwable $exception) {
            return $this->failed($exception);
        }

        if ($result->payment === null) {
            return $this->ok();
        }

        try {
            $settle->handle($result->payment);
        } catch (BillingException $exception) {
            // A genuine event about a payment the application did not open, or one
            // that disagrees with it. Nothing changed, and a retry would not
            // change that.
            return $this->refused($exception, 422, [
                'reference' => $result->payment->reference,
                'payment_id' => $result->payment->paymentId,
            ]);
        } catch (Throwable $exception) {
            return $this->failed($exception);
        }

        return $this->ok();
    }

    /**
     * The event exactly as Wompi sent it. The payload is decoded from the raw
     * body rather than read from the request, because the global
     * `TrimStrings` and `ConvertEmptyStringsToNull` middleware rewrite the
     * parsed JSON — and a signature is over what was sent, not over a cleaned
     * copy. A body that is not a JSON object becomes an empty payload, which
     * the driver refuses for having no signature.
     */
    private function webhookFrom(Request $request): WebhookRequest
    {
        $rawBody = (string) $request->getContent();
        $payload = json_decode($rawBody, true);

        /** @var array<string, mixed> $payload */
        $payload = is_array($payload) ? $payload : [];

        return new WebhookRequest(
            payload: $payload,
            headers: array_filter(['x-event-checksum' => $request->header('X-Event-Checksum')]),
            rawBody: $rawBody,
        );
    }

    private function ok(): JsonResponse
    {
        return response()->json(['status' => 'ok']);
    }

    /**
     * @param  array<string, string>  $context
     */
    private function refused(BillingException $exception, int $status, array $context = []): JsonResponse
    {
        Log::warning('A Wompi webhook was refused.', [
            'reason' => $exception->getMessage(),
            ...($exception instanceof WompiException ? $exception->context() : []),
            ...$context,
        ]);

        return response()->json(['status' => 'rejected'], $status);
    }

    private function failed(Throwable $exception): JsonResponse
    {
        report($exception);

        return response()->json(['status' => 'error'], 500);
    }
}
