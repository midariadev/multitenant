<?php

use Midariadev\Multitenant\Billing\BillingManager;
use Midariadev\Multitenant\Billing\Data\CheckoutRequest;
use Midariadev\Multitenant\Billing\Data\CheckoutResponse;
use Midariadev\Multitenant\Billing\Data\PaymentResponse;
use Midariadev\Multitenant\Billing\Data\WebhookRequest;
use Midariadev\Multitenant\Billing\Data\WebhookResult;
use Midariadev\Multitenant\Billing\Enums\PaymentStatus;
use Midariadev\Multitenant\Billing\Exceptions\BillingException;
use Midariadev\Multitenant\Billing\Facades\Billing;
use Midariadev\Multitenant\Billing\Testing\FakeBillingDriver;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\AssertionFailedError;

function subscriptionCheckout(string $reference = 'SUB-123', int $amount = 99000): CheckoutRequest
{
    return new CheckoutRequest(
        reference: $reference,
        amount: $amount,
        currency: 'COP',
        customerEmail: 'owner@example.com',
        metadata: ['plan' => 'starter'],
    );
}

test('faking replaces every driver, the default and the named ones', function () {
    // Given a default that could not even be built
    config(['multitenant-billing.default' => 'nowhere']);

    // When
    $fake = Billing::fake();

    // Then
    expect(Billing::driver())->toBe($fake)
        ->and(Billing::driver('wompi'))->toBe($fake)
        ->and(app(BillingManager::class)->driver())->toBe($fake);
});

test('a faked checkout never reaches a provider', function () {
    Http::preventStrayRequests();
    Billing::fake();

    $response = Billing::createCheckout(subscriptionCheckout());

    expect($response)->toBeInstanceOf(CheckoutResponse::class)
        ->and($response->provider)->toBe(FakeBillingDriver::PROVIDER);
    Http::assertNothingSent();
});

test('the fake answers deterministically', function () {
    Billing::fake();

    $first = Billing::createCheckout(subscriptionCheckout('SUB-1'));
    $second = Billing::createCheckout(subscriptionCheckout('SUB-2'));

    expect($first->toArray())->toBe([
        'provider' => 'fake',
        'reference' => 'SUB-1',
        'checkout_url' => 'https://billing.test/checkout/SUB-1',
        'status' => 'pending',
        'checkout_id' => 'fake-checkout-1',
        'metadata' => [],
    ])->and($second->checkoutId)->toBe('fake-checkout-2');
});

test('the fake reports the latest checkout as a pending payment', function () {
    Billing::fake();
    Billing::createCheckout(subscriptionCheckout());

    $payment = Billing::getPayment('pay_1');

    expect($payment->toArray())->toMatchArray([
        'payment_id' => 'pay_1',
        'reference' => 'SUB-123',
        'amount' => 99000,
        'currency' => 'COP',
        'status' => 'pending',
    ]);
});

test('the fake does not invent a payment without a checkout', function () {
    Billing::fake();

    Billing::getPayment('pay_1');
})->throws(BillingException::class, 'Payment [pay_1] was not found.');

test('a faked webhook is ignored unless told otherwise', function () {
    Billing::fake();

    expect(Billing::handleWebhook(new WebhookRequest(['event' => 'x']))->isIgnored())->toBeTrue();
});

test('the fake records every call', function () {
    $fake = Billing::fake();

    Billing::createCheckout(subscriptionCheckout());
    Billing::getPayment('pay_1');
    Billing::handleWebhook(new WebhookRequest(['event' => 'transaction.updated']));

    expect($fake->checkouts())->toHaveCount(1)
        ->and($fake->checkouts()[0]->reference)->toBe('SUB-123')
        ->and($fake->paymentQueries())->toBe(['pay_1'])
        ->and($fake->webhooks()[0]->payload)->toBe(['event' => 'transaction.updated']);
});

test('the assertions pass on what happened', function () {
    Billing::fake();

    Billing::createCheckout(subscriptionCheckout('SUB-123'));
    Billing::createCheckout(subscriptionCheckout('SUB-123'));
    Billing::createCheckout(subscriptionCheckout('SUB-456', 199900));
    Billing::getPayment('pay_1');
    Billing::handleWebhook(new WebhookRequest(['event' => 'transaction.updated', 'data' => ['id' => 'pay_1']]));

    Billing::assertCheckoutCreated()
        ->assertCheckoutCreated(['reference' => 'SUB-123', 'amount' => 99000, 'currency' => 'COP'])
        ->assertCheckoutCreated(['metadata.plan' => 'starter'])
        ->assertCheckoutCreated(fn (CheckoutRequest $checkout): bool => $checkout->amount === 199900)
        ->assertCheckoutCreatedTimes(3)
        ->assertCheckoutCreatedTimes(2, ['reference' => 'SUB-123'])
        ->assertCheckoutNotCreated(['reference' => 'SUB-999'])
        ->assertPaymentQueried()
        ->assertPaymentQueried('pay_1')
        ->assertWebhookHandled()
        ->assertWebhookHandled(['data.id' => 'pay_1'])
        ->assertWebhookHandled(fn (WebhookRequest $webhook): bool => $webhook->payload['event'] === 'transaction.updated');
});

test('nothing dispatched passes when the fake was never asked', function () {
    Billing::fake();

    Billing::assertNothingDispatched()->assertCheckoutCreatedTimes(0)->assertCheckoutNotCreated();
});

test('a failing checkout assertion says what was expected and what happened', function () {
    Billing::fake();
    Billing::createCheckout(subscriptionCheckout('SUB-9', 199900));

    expect(fn () => Billing::assertCheckoutCreated(['reference' => 'SUB-123', 'amount' => 99000, 'currency' => 'COP']))
        ->toThrow(function (AssertionFailedError $error) {
            expect($error->getMessage())
                ->toContain("Expected Billing checkout to be created with:\n\n  reference: SUB-123\n  amount: 99000\n  currency: COP")
                ->toContain("Actual calls:\n\n  #1 reference: SUB-9, amount: 199900, currency: COP");
        });
});

test('a failing assertion says when there were no calls at all', function () {
    Billing::fake();

    expect(fn () => Billing::assertCheckoutCreated())
        ->toThrow(AssertionFailedError::class, "Actual calls:\n\n  (none)");
});

test('every assertion fails when its expectation is not met', function (Closure $act, Closure $assert, string $message) {
    Billing::fake();
    $act();

    expect($assert)->toThrow(AssertionFailedError::class, $message);
})->with([
    'checkout not created' => [fn () => null, fn () => Billing::assertCheckoutCreated(), 'Expected Billing checkout to be created.'],
    'an attribute that is not there' => [fn () => Billing::createCheckout(subscriptionCheckout()), fn () => Billing::assertCheckoutCreated(['metadata.business' => 'x']), 'metadata.business: x'],
    'a callback that matches nothing' => [fn () => Billing::createCheckout(subscriptionCheckout()), fn () => Billing::assertCheckoutCreated(fn (): bool => false), 'matching the given callback'],
    'checkout created too few times' => [fn () => Billing::createCheckout(subscriptionCheckout()), fn () => Billing::assertCheckoutCreatedTimes(2), 'created 2 time(s), it was created 1 time(s)'],
    'checkout created when it should not be' => [fn () => Billing::createCheckout(subscriptionCheckout()), fn () => Billing::assertCheckoutNotCreated(['reference' => 'SUB-123']), 'Expected no Billing checkout to be created'],
    'payment not queried' => [fn () => null, fn () => Billing::assertPaymentQueried(), 'Expected Billing payment to be queried.'],
    'another payment queried' => [fn () => Billing::getPaymentReturns(new PaymentResponse('fake', 'pay_2', 'SUB-1', 1, 'COP', PaymentStatus::Pending))->getPayment('pay_2'), fn () => Billing::assertPaymentQueried('pay_1'), '#1 payment_id: pay_2'],
    'webhook not handled' => [fn () => null, fn () => Billing::assertWebhookHandled(), 'Expected Billing webhook to be handled.'],
    'another webhook handled' => [fn () => Billing::handleWebhook(new WebhookRequest(['event' => 'a'])), fn () => Billing::assertWebhookHandled(['event' => 'b']), '#1 event: a'],
    'something dispatched' => [fn () => Billing::createCheckout(subscriptionCheckout()), fn () => Billing::assertNothingDispatched(), 'createCheckout: reference: SUB-123'],
]);

test('responses can be configured', function () {
    $payment = new PaymentResponse('fake', 'pay_1', 'SUB-123', 99000, 'COP', PaymentStatus::Approved);

    Billing::fake()
        ->createCheckoutReturns(CheckoutResponse::success('fake', 'SUB-123', 'https://pay.test/custom', 'chk_42'))
        ->getPaymentReturns($payment)
        ->handleWebhookReturns(WebhookResult::forPayment('fake', $payment, 'evt_1'));

    expect(Billing::createCheckout(subscriptionCheckout())->checkoutUrl)->toBe('https://pay.test/custom')
        ->and(Billing::getPayment('pay_1')->isApproved())->toBeTrue()
        ->and(Billing::handleWebhook(new WebhookRequest([]))->payment)->toBe($payment);
});

test('responses can be built from the call', function () {
    Billing::fake()
        ->createCheckoutReturns(fn (CheckoutRequest $request): CheckoutResponse => CheckoutResponse::success('fake', $request->reference, 'https://pay.test/'.$request->amount))
        ->getPaymentReturns(fn (string $id): PaymentResponse => new PaymentResponse('fake', $id, 'SUB-'.$id, 10, 'COP', PaymentStatus::Declined));

    expect(Billing::createCheckout(subscriptionCheckout())->checkoutUrl)->toBe('https://pay.test/99000')
        ->and(Billing::getPayment('7')->reference)->toBe('SUB-7');
});

test('failures can be configured and the call is still recorded', function (Closure $fail, Closure $call, string $message) {
    $fake = Billing::fake();
    $fail($fake);

    expect($call)->toThrow(BillingException::class, $message)
        ->and(count($fake->checkouts()) + count($fake->paymentQueries()) + count($fake->webhooks()))->toBe(1);
})->with([
    'checkout' => [fn (FakeBillingDriver $fake) => $fake->createCheckoutFails(), fn () => Billing::createCheckout(subscriptionCheckout()), 'refused the checkout'],
    'payment' => [fn (FakeBillingDriver $fake) => $fake->getPaymentFails(new BillingException('Provider is down')), fn () => Billing::getPayment('pay_1'), 'Provider is down'],
    'webhook' => [fn (FakeBillingDriver $fake) => $fake->handleWebhookFails(new BillingException('Bad signature')), fn () => Billing::handleWebhook(new WebhookRequest([])), 'Bad signature'],
]);

test('a failed checkout is still recorded as attempted', function () {
    Billing::fake()->createCheckoutFails(new BillingException('Refused'));

    expect(fn () => Billing::createCheckout(subscriptionCheckout()))->toThrow(BillingException::class);

    Billing::assertCheckoutCreated(['reference' => 'SUB-123']);
});

test('configuring an answer clears an earlier failure', function () {
    Billing::fake()
        ->createCheckoutFails()
        ->createCheckoutReturns(CheckoutResponse::success('fake', 'SUB-123', 'https://pay.test/ok'));

    expect(Billing::createCheckout(subscriptionCheckout())->checkoutUrl)->toBe('https://pay.test/ok');
});

test('a fresh fake forgets what the previous one recorded', function () {
    Billing::fake();
    Billing::createCheckout(subscriptionCheckout());

    Billing::fake();

    Billing::assertNothingDispatched();
});

test('the fake finds nothing by reference unless told otherwise, and records the search', function () {
    Http::preventStrayRequests();
    $fake = Billing::fake();

    expect(Billing::findPaymentByReference('SUB-1'))->toBeNull()
        ->and($fake->referenceSearches())->toBe(['SUB-1']);

    Billing::assertPaymentSearchedByReference()
        ->assertPaymentSearchedByReference('SUB-1')
        ->assertPaymentNotSearchedByReference('SUB-2');
    Http::assertNothingSent();
});

test('the fake answers a reference search as configured', function () {
    $payment = new PaymentResponse('fake', 'pay_1', 'SUB-1', 99000, 'COP', PaymentStatus::Approved);

    Billing::fake()->findPaymentByReferenceReturns($payment);
    expect(Billing::findPaymentByReference('SUB-1'))->toBe($payment);

    Billing::fake()->findPaymentByReferenceReturns(fn (string $reference): ?PaymentResponse => $reference === 'SUB-1' ? $payment : null);
    expect(Billing::findPaymentByReference('SUB-1'))->toBe($payment)
        ->and(Billing::findPaymentByReference('SUB-2'))->toBeNull();

    Billing::fake()->findPaymentByReferenceReturns($payment)->findPaymentByReferenceReturns(null);
    expect(Billing::findPaymentByReference('SUB-1'))->toBeNull();
});

test('a reference search can be told to fail, and is still recorded', function () {
    $fake = Billing::fake()->findPaymentByReferenceFails(new BillingException('Provider is down'));

    expect(fn () => Billing::findPaymentByReference('SUB-1'))->toThrow(BillingException::class, 'Provider is down')
        ->and($fake->referenceSearches())->toBe(['SUB-1']);
});

test('the reference search assertions fail with what happened', function () {
    Billing::fake();
    Billing::findPaymentByReference('SUB-9');

    expect(fn () => Billing::assertPaymentSearchedByReference('SUB-1'))
        ->toThrow(AssertionFailedError::class, "reference: SUB-1\n\nActual calls:\n\n  #1 reference: SUB-9")
        ->and(fn () => Billing::assertPaymentNotSearchedByReference('SUB-9'))
        ->toThrow(AssertionFailedError::class, 'Expected no Billing payment to be searched for by reference')
        ->and(fn () => Billing::assertNothingDispatched())
        ->toThrow(AssertionFailedError::class, 'findPaymentByReference: SUB-9');
});

test('the fake records every reference search, in order', function () {
    $fake = Billing::fake();

    Billing::findPaymentByReference('SUB-1');
    Billing::findPaymentByReference('SUB-2');
    Billing::findPaymentByReference('SUB-1');

    expect($fake->referenceSearches())->toBe(['SUB-1', 'SUB-2', 'SUB-1']);
    Billing::assertPaymentSearchedByReference('SUB-2');
});
