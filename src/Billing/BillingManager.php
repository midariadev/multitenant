<?php

namespace Midariadev\Multitenant\Billing;

use Midariadev\Multitenant\Billing\Contracts\BillingDriver;
use Midariadev\Multitenant\Billing\Data\CheckoutRequest;
use Midariadev\Multitenant\Billing\Data\CheckoutResponse;
use Midariadev\Multitenant\Billing\Data\PaymentResponse;
use Midariadev\Multitenant\Billing\Data\WebhookRequest;
use Midariadev\Multitenant\Billing\Data\WebhookResult;
use Midariadev\Multitenant\Billing\Testing\FakeBillingDriver;
use Illuminate\Support\Manager;
use InvalidArgumentException;

/**
 * Resolves the payment provider behind `Billing::` and hands it the call.
 *
 * Drivers come from `billing.drivers`: each entry names its `class`, which
 * must implement `BillingDriver`, and the rest of the entry is passed to that
 * class as `$config`. Adding a provider is adding a driver and a config
 * block — nothing here knows any provider by name.
 */
class BillingManager extends Manager
{
    /**
     * Stands in for every driver once `fake()` has been called.
     */
    private ?FakeBillingDriver $fake = null;

    public function getDefaultDriver(): ?string
    {
        $driver = $this->config->get('multitenant-billing.default');

        return is_string($driver) && $driver !== '' ? $driver : null;
    }

    /**
     * @param  string|null  $driver
     */
    public function driver($driver = null): BillingDriver
    {
        if ($this->fake !== null) {
            return $this->fake;
        }

        $instance = parent::driver($driver);

        if (! $instance instanceof BillingDriver) {
            throw new InvalidArgumentException(sprintf('Billing driver [%s] must implement %s.', $driver ?? $this->getDefaultDriver(), BillingDriver::class));
        }

        return $instance;
    }

    public function createCheckout(CheckoutRequest $request): CheckoutResponse
    {
        return $this->driver()->createCheckout($request);
    }

    public function getPayment(string $paymentId): PaymentResponse
    {
        return $this->driver()->getPayment($paymentId);
    }

    public function findPaymentByReference(string $reference): ?PaymentResponse
    {
        return $this->driver()->findPaymentByReference($reference);
    }

    public function handleWebhook(WebhookRequest $request): WebhookResult
    {
        return $this->driver()->handleWebhook($request);
    }

    /**
     * Answer every driver, default or named, with a fresh fake that records
     * what it is asked and never reaches a provider.
     */
    public function fake(): FakeBillingDriver
    {
        return $this->fake = new FakeBillingDriver;
    }

    /**
     * Build a driver from its `billing.drivers` entry. A creator registered
     * with `extend()` still wins, as in every Laravel manager.
     *
     * @param  string  $driver
     */
    protected function createDriver($driver): mixed
    {
        if (isset($this->customCreators[$driver])) {
            return $this->callCustomCreator($driver);
        }

        $config = $this->config->get("multitenant-billing.drivers.{$driver}");

        if (! is_array($config)) {
            throw new InvalidArgumentException("Billing driver [{$driver}] is not configured.");
        }

        $class = $config['class'] ?? null;

        if (! is_string($class) || $class === '') {
            throw new InvalidArgumentException("Billing driver [{$driver}] has no class.");
        }

        if (! class_exists($class)) {
            throw new InvalidArgumentException("Billing driver [{$driver}] points at [{$class}], which does not exist.");
        }

        if (! is_subclass_of($class, BillingDriver::class)) {
            throw new InvalidArgumentException("Billing driver [{$driver}] class [{$class}] must implement ".BillingDriver::class.'.');
        }

        return $this->container->make($class, ['config' => $config]);
    }
}
