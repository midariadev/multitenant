<?php

namespace Midariadev\Multitenant\Actions\Billing;

use Midariadev\Multitenant\Billing\Data\CheckoutRequest;
use Midariadev\Multitenant\Billing\Data\CheckoutResponse;
use Midariadev\Multitenant\Billing\Enums\PaymentStatus;
use Midariadev\Multitenant\Billing\Exceptions\BillingException;
use Midariadev\Multitenant\Billing\Facades\Billing;
use Midariadev\Multitenant\Enums\SubscriptionInterval;
use Midariadev\Multitenant\Models\BillingPayment;
use Midariadev\Multitenant\Models\Plan;
use Midariadev\Multitenant\Models\Subscription;
use Midariadev\Multitenant\Support\Billing\ChargeNotConfigured;
use Midariadev\Multitenant\Support\Billing\ChargeQuote;
use Midariadev\Multitenant\Support\Billing\SubscriptionCharge;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Opens a checkout for a subscription's plan with the configured billing
 * provider, without knowing which one it is.
 *
 * The pending payment is created — and committed — before the provider is
 * called, and its reference is the one the provider receives, so whatever the
 * provider later reports lands on that row. No transaction is held open
 * across the call.
 *
 * A period is paid through one attempt at a time. The pending payment for
 * the subscription's next period (`Subscription::nextPeriodKey()`) holds that
 * period's `pending_key`, which a unique index gives to one row only, and the
 * subscription row is locked while the attempt is chosen, so two checkouts
 * opened at once end on the same payment:
 *
 * - none pending: a new one is opened;
 * - one pending that the provider has not reported on: it is reused — same
 *   reference, same checkout — so a second tab or a second click cannot
 *   become a second charge;
 * - one pending that the provider already knows a transaction for: the
 *   payment is under way (a bank transfer being confirmed, say) and opening
 *   it again could start another transaction, so the checkout is refused
 *   until it settles; the reconciliation keeps asking about it by its id;
 * - a declined, cancelled or failed one holds nothing, so the next attempt
 *   is a new payment.
 *
 * A pending attempt stops holding its period, and stays as it is, when it can
 * no longer be followed — older than
 * `billing.pending_reconciliation.search_by_reference_for_hours` without a
 * provider id, past which nothing looks for it — or when it no longer charges
 * what the subscription would be charged now. If it is paid after all, the
 * settlement still buys the period once and leaves the other refund due.
 *
 * What it charges is `SubscriptionCharge`'s quote — the plan's price before
 * taxes plus the taxes on it, worked out here and never sent by the browser —
 * and the payment keeps that breakdown beside its total. While the tax
 * treatment is not decided (`billing.tax`), no payment is opened at all.
 *
 * Nothing here activates the subscription: the customer coming back from the
 * checkout proves nothing, only the provider's report on the payment does.
 */
class StartSubscriptionCheckout
{
    public function __construct(
        private CreateBillingPayment $createBillingPayment,
        private SubscriptionCharge $charge,
    ) {}

    /**
     * @throws ValidationException when the subscription cannot be paid for, or a payment for its period is under way.
     * @throws BillingException when the provider could not open the checkout; a new attempt is then recorded as failed.
     */
    public function handle(Subscription $subscription, ?string $customerEmail = null): CheckoutResponse
    {
        $provider = Billing::getDefaultDriver() ?? throw new BillingException('No billing driver is configured.');

        [$payment, $opened] = $this->attemptFor($subscription, $provider);

        $request = new CheckoutRequest(
            reference: $payment->reference,
            amount: $payment->amount,
            currency: $payment->currency,
            customerEmail: $customerEmail,
            redirectUrl: $this->returnUrl($payment),
            metadata: [
                'subscription_id' => $subscription->id,
                'payment_id' => $payment->id,
                'plan' => $payment->plan()->firstOrFail()->code,
                'interval' => $payment->interval->value,
            ],
            expiresAt: $this->expiryOf($payment),
            taxes: $payment->checkoutTaxes(),
        );

        try {
            // The driver the payment was recorded against, by name, so a
            // change of default in between cannot split the two.
            return Billing::driver($payment->provider)->createCheckout($request);
        } catch (Throwable $exception) {
            // A reused attempt may already have reached the customer; only
            // one that never left the application is known to have failed.
            if ($opened) {
                $this->recordFailure($payment, $exception);
            }

            throw $exception;
        }
    }

    /**
     * The payment this checkout is for, and whether it was opened just now.
     * The other request of a pair that raced past the lock is refused by the
     * unique `pending_key`; it then finds the winner's attempt and reuses it.
     *
     * @return array{0: BillingPayment, 1: bool}
     */
    private function attemptFor(Subscription $subscription, string $provider): array
    {
        $this->releaseUnfollowableAttempt($subscription, $provider);

        try {
            return DB::transaction(fn (): array => $this->openOrReuse($subscription->id, $provider));
        } catch (UniqueConstraintViolationException) {
            // Caught outside the transaction: inside it, PostgreSQL has
            // already aborted every statement that would follow.
            return DB::transaction(fn (): array => $this->openOrReuse($subscription->id, $provider));
        }
    }

    /**
     * Decided with the subscription row locked, so its period and its state
     * cannot move while the attempt is chosen.
     *
     * @return array{0: BillingPayment, 1: bool}
     */
    private function openOrReuse(string $subscriptionId, string $provider): array
    {
        $subscription = Subscription::query()->whereKey($subscriptionId)->lockForUpdate()->firstOrFail();
        $plan = $this->payablePlanOf($subscription);
        $quote = $this->quoteFor($plan);
        $period = $subscription->nextPeriodKey();

        $pending = BillingPayment::query()->where('pending_key', $period)->first();

        if ($pending !== null) {
            return [$pending, false];
        }

        return [$this->createBillingPayment->handle(
            subscription: $subscription,
            plan: $plan,
            interval: $subscription->interval,
            provider: $provider,
            amount: $quote->total,
            currency: $quote->currency,
            pendingKey: $period,
            quote: $quote,
        ), true];
    }

    /**
     * Frees the period held by a pending attempt that should no longer stand
     * for it: one nothing looks for any more, or one that charges other
     * terms than the subscription's now (its plan, price or tax decision
     * changed since, or it was opened before taxes were worked out).
     * The payment itself is left Pending and untouched — if it was paid after
     * all, its report still settles it.
     *
     * Done in its own transaction, locking only that payment, so the lock
     * order matches the settlement's (payment, then subscription).
     */
    private function releaseUnfollowableAttempt(Subscription $subscription, string $provider): void
    {
        $period = $subscription->nextPeriodKey();
        $pending = BillingPayment::query()->where('pending_key', $period)->first();

        if ($pending === null || ! $this->isUnfollowable($pending, $subscription, $provider)) {
            return;
        }

        DB::transaction(function () use ($pending, $period, $subscription, $provider): void {
            $locked = BillingPayment::query()->whereKey($pending->id)->lockForUpdate()->first();

            if ($locked === null
                || $locked->pending_key !== $period
                || ! $this->isUnfollowable($locked, $subscription, $provider)) {
                return;
            }

            $locked->pending_key = null;
            $locked->save();

            Log::info('A pending billing payment no longer holds its period; a new checkout may replace it.', [
                'payment_id' => $locked->id,
                'reference' => $locked->reference,
                'subscription_id' => $subscription->id,
                'opened_at' => $locked->created_at?->toIso8601String(),
            ]);
        });
    }

    /**
     * A payment the provider already reported on is followed by its id for as
     * long as it takes, so it always keeps its period. Without a tax decision
     * nothing can be quoted to compare it with, and the checkout is refused
     * anyway: the attempt keeps its period rather than be judged against the
     * bare plan price.
     */
    private function isUnfollowable(BillingPayment $payment, Subscription $subscription, string $provider): bool
    {
        if ($payment->status !== PaymentStatus::Pending || $payment->provider_payment_id !== null) {
            return false;
        }

        $searchedFor = (int) config('multitenant-billing.pending_reconciliation.search_by_reference_for_hours');
        $plan = $subscription->plan()->first();
        $quote = $plan === null ? null : $this->tryQuote($plan);

        return $payment->created_at?->lessThanOrEqualTo(now()->subHours($searchedFor)) === true
            || $plan === null
            || $payment->plan_id !== $plan->id
            || $payment->interval !== $subscription->interval
            || ($quote !== null && ! $payment->chargesAsQuoted($quote))
            || $payment->provider !== $provider;
    }

    /**
     * Whether a checkout could be opened for the subscription right now — the
     * same rules `handle()` enforces, for a page deciding whether to offer one.
     */
    public function canStart(Subscription $subscription): bool
    {
        return $this->refusalFor($subscription, $subscription->plan()->first(), charging: true) === null;
    }

    /**
     * Whether the subscription could be paid for but for the tax treatment,
     * which is not decided (or is written wrong): the page says online
     * payment is unavailable instead of offering the button. It says why to
     * nobody; `handle()` still refuses on its own.
     */
    public function awaitsChargeSetup(Subscription $subscription): bool
    {
        return ! $this->charge->isConfigured()
            && $this->refusalFor($subscription, $subscription->plan()->first()) === null;
    }

    /**
     * What the plan costs now, taxes included. A tax decision missing or
     * written wrong was already refused (`refusalFor()`); one that changed
     * in between is refused the same way.
     */
    private function quoteFor(Plan $plan): ChargeQuote
    {
        return $this->tryQuote($plan) ?? throw ValidationException::withMessages(['subscription' => $this->notConfiguredMessage()]);
    }

    private function tryQuote(Plan $plan): ?ChargeQuote
    {
        try {
            return $this->charge->quote($plan);
        } catch (ChargeNotConfigured) {
            return null;
        }
    }

    private function notConfiguredMessage(): string
    {
        return (string) __('Online payments are temporarily unavailable. Contact support to activate your plan.');
    }

    /**
     * The plan the checkout charges for.
     */
    private function payablePlanOf(Subscription $subscription): Plan
    {
        $plan = $subscription->plan()->first();
        $refusal = $this->refusalFor($subscription, $plan, charging: true);

        if ($refusal !== null || $plan === null) {
            throw ValidationException::withMessages(['subscription' => $refusal ?? (string) __('This subscription has no plan to pay for.')]);
        }

        return $plan;
    }

    /**
     * Why the subscription cannot be paid for, or null when it can. Plans
     * carry a monthly price only, so a yearly subscription has no amount to
     * charge yet. An active one before its renewal window is told when the
     * window opens, as a day of the business's own calendar.
     *
     * Opening a payment (`$charging`) also needs the tax treatment decided;
     * the page asks the same (`canStart()`, `awaitsChargeSetup()`).
     */
    private function refusalFor(Subscription $subscription, ?Plan $plan, bool $charging = false): ?string
    {
        $renewalOpensAt = $subscription->renewalOpensAt();

        return match (true) {
            ! $subscription->canStartCheckout() && $subscription->isActive() && $renewalOpensAt !== null => (string) __('This subscription is already paid for. It can be renewed from :date.', [
                'date' => $renewalOpensAt->setTimezone($subscription->business->timezone)->toDateString(),
            ]),
            ! $subscription->canStartCheckout() => (string) __('This subscription cannot be paid for in its current state.'),
            $plan === null || $plan->monthly_price <= 0 => (string) __('This subscription has no plan to pay for.'),
            $subscription->interval !== SubscriptionInterval::Monthly => (string) __('Only monthly billing can be paid online for now.'),
            $this->hasPaymentUnderWay($subscription) => (string) __('A payment for this period is already being processed. Wait for it to be confirmed before paying again.'),
            $charging && ! $this->charge->isConfigured() => $this->notConfiguredMessage(),
            default => null,
        };
    }

    /**
     * The period's pending payment when the provider already knows a
     * transaction for it and has not settled it: opening the checkout again
     * could start a second one, so the business follows this one instead.
     */
    public function paymentUnderWay(Subscription $subscription): ?BillingPayment
    {
        return BillingPayment::query()
            ->where('pending_key', $subscription->nextPeriodKey())
            ->whereNotNull('provider_payment_id')
            ->first();
    }

    private function hasPaymentUnderWay(Subscription $subscription): bool
    {
        return $this->paymentUnderWay($subscription) !== null;
    }

    /**
     * The moment the attempt stops holding its period because nothing looks
     * for it any more (`isUnfollowable()`), so the checkout stops taking a
     * payment then too. Counted from when the attempt was opened, never from
     * now: a reused attempt gets the same expiry, never a longer one.
     */
    private function expiryOf(BillingPayment $payment): CarbonImmutable
    {
        $openedAt = CarbonImmutable::instance($payment->created_at ?? now());

        return $openedAt->addHours((int) config('multitenant-billing.pending_reconciliation.search_by_reference_for_hours'));
    }

    /**
     * Where the provider sends the customer back: the page that follows this
     * payment until its webhook settles it. Built from `APP_URL`, like every
     * link that leaves the application, never from the request's host.
     * Landing there conbusinesses nothing.
     */
    private function returnUrl(BillingPayment $payment): string
    {
        return rtrim((string) config('app.url'), '/').route('multitenant.payments.show', $payment, absolute: false);
    }

    /**
     * The attempt stays on record: the provider broke on the way, which is
     * what `Failed` means. It never reached the customer, so no report about
     * it can follow.
     */
    private function recordFailure(BillingPayment $payment, Throwable $exception): void
    {
        if (! $payment->status->canTransitionTo(PaymentStatus::Failed)) {
            return;
        }

        $payment->fill([
            'status' => PaymentStatus::Failed,
            'metadata' => [
                ...($payment->metadata ?? []),
                'checkout_error' => $exception->getMessage(),
            ],
        ])->save();
    }
}
