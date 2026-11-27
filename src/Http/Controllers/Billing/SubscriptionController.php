<?php

namespace Midariadev\Multitenant\Http\Controllers\Billing;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Midariadev\Multitenant\Actions\Billing\ConfirmBillingPaymentWithProvider;
use Midariadev\Multitenant\Actions\Billing\StartSubscriptionCheckout;
use Midariadev\Multitenant\Billing\Enums\PaymentStatus;
use Midariadev\Multitenant\Billing\Exceptions\BillingException;
use Midariadev\Multitenant\Http\Resources\BillingPaymentResource;
use Midariadev\Multitenant\Models\Subscription;

class SubscriptionController
{
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->subscription($request)->load('plan.entitlements'));
    }

    public function checkout(Request $request, StartSubscriptionCheckout $checkout): JsonResponse
    {
        $subscription = $this->subscription($request);

        try {
            $response = $checkout->handle($subscription, $request->user(config('multitenant.guard'))->email);
        } catch (BillingException $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'checkout' => __('The payment provider could not open the checkout. Try again in a few minutes.'),
            ]);
        }

        return response()->json(['checkout_url' => $response->checkoutUrl]);
    }

    public function payments(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate(['status' => ['sometimes', 'string', 'in:'.implode(',', array_column(PaymentStatus::cases(), 'value'))]]);
        $status = $filters['status'] ?? null;

        $payments = $this->subscription($request)->payments()
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->with('plan')
            ->latest()
            ->orderByDesc('id')
            ->paginate(15)
            ->appends($filters);

        return BillingPaymentResource::collection($payments);
    }

    public function payment(Request $request, string $payment, ConfirmBillingPaymentWithProvider $confirm): BillingPaymentResource|RedirectResponse
    {
        $payment = $this->subscription($request)->payments()->with('plan')->findOrFail($payment);

        if ($request->query->has('id')) {
            $id = $request->query('id');

            if (is_string($id) && trim($id) !== '' && strlen($id) <= 255 && ! $payment->status->isFinal()) {
                RateLimiter::attempt('multitenant-payment-return:'.$payment->id, 5, function () use ($confirm, $payment, $id): void {
                    try {
                        $confirm->handle($payment, $id);
                    } catch (BillingException|\InvalidArgumentException $exception) {
                        report($exception);
                    }
                }, 600);
            }

            return redirect()->route('multitenant.payments.show', $payment);
        }

        return new BillingPaymentResource($payment);
    }

    private function subscription(Request $request): Subscription
    {
        $user = $request->user(config('multitenant.guard'));
        $membership = $user->currentMembership();
        abort_unless($membership?->role->managesBusiness(), 403);

        return Subscription::query()->where('business_id', $membership->business_id)->firstOrFail();
    }
}
