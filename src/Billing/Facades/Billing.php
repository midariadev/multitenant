<?php

namespace Midariadev\Multitenant\Billing\Facades;

use Midariadev\Multitenant\Billing\BillingManager;
use Midariadev\Multitenant\Billing\Contracts\BillingDriver;
use Midariadev\Multitenant\Billing\Data\CheckoutRequest;
use Midariadev\Multitenant\Billing\Data\CheckoutResponse;
use Midariadev\Multitenant\Billing\Data\PaymentResponse;
use Midariadev\Multitenant\Billing\Data\WebhookRequest;
use Midariadev\Multitenant\Billing\Data\WebhookResult;
use Midariadev\Multitenant\Billing\Testing\FakeBillingDriver;
use Closure;
use Illuminate\Support\Facades\Facade;

/**
 * @method static BillingDriver driver(string|null $driver = null)
 * @method static string|null getDefaultDriver()
 * @method static CheckoutResponse createCheckout(CheckoutRequest $request)
 * @method static PaymentResponse getPayment(string $paymentId)
 * @method static PaymentResponse|null findPaymentByReference(string $reference)
 * @method static WebhookResult handleWebhook(WebhookRequest $request)
 * @method static FakeBillingDriver assertCheckoutCreated(array<string, mixed>|Closure(CheckoutRequest): bool|null $expected = null)
 * @method static FakeBillingDriver assertCheckoutCreatedTimes(int $times, array<string, mixed>|Closure(CheckoutRequest): bool|null $expected = null)
 * @method static FakeBillingDriver assertCheckoutNotCreated(array<string, mixed>|Closure(CheckoutRequest): bool|null $expected = null)
 * @method static FakeBillingDriver assertPaymentQueried(string|null $paymentId = null)
 * @method static FakeBillingDriver assertPaymentSearchedByReference(string|null $reference = null)
 * @method static FakeBillingDriver assertPaymentNotSearchedByReference(string|null $reference = null)
 * @method static FakeBillingDriver assertWebhookHandled(array<string, mixed>|Closure(WebhookRequest): bool|null $expected = null)
 * @method static FakeBillingDriver assertNothingDispatched()
 *
 * @see BillingManager
 * @see FakeBillingDriver
 */
class Billing extends Facade
{
    /**
     * Swap every billing driver for a fake that records calls instead of
     * reaching a provider, and return it to configure answers and failures.
     */
    public static function fake(): FakeBillingDriver
    {
        /** @var BillingManager $manager */
        $manager = static::getFacadeRoot();

        return $manager->fake();
    }

    protected static function getFacadeAccessor(): string
    {
        return BillingManager::class;
    }
}
