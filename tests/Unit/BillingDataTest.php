<?php

use Midariadev\Multitenant\Billing\Data\CheckoutRequest;
use Midariadev\Multitenant\Billing\Data\CheckoutResponse;
use Midariadev\Multitenant\Billing\Data\CheckoutTax;
use Midariadev\Multitenant\Billing\Data\PaymentResponse;
use Midariadev\Multitenant\Billing\Data\WebhookRequest;
use Midariadev\Multitenant\Billing\Data\WebhookResult;
use Midariadev\Multitenant\Billing\Enums\PaymentStatus;
use Midariadev\Multitenant\Billing\Enums\TaxType;

test('a checkout request keeps OperaHQ\'s own terms', function () {
    // When
    $request = new CheckoutRequest(
        reference: 'SUB-123',
        amount: 99000,
        currency: 'cop',
        customerEmail: 'owner@example.com',
        redirectUrl: 'https://operahq.test/settings/subscription',
        metadata: ['plan' => 'starter'],
    );

    // Then
    expect($request->toArray())->toBe([
        'reference' => 'SUB-123',
        'amount' => 99000,
        'currency' => 'COP',
        'customer_email' => 'owner@example.com',
        'redirect_url' => 'https://operahq.test/settings/subscription',
        'metadata' => ['plan' => 'starter'],
        'expires_at' => null,
        'taxes' => [],
    ]);
});

test('a checkout request only needs a reference, an amount and a currency', function () {
    $request = new CheckoutRequest('SUB-1', 99900, 'COP');

    expect($request->customerEmail)->toBeNull()
        ->and($request->redirectUrl)->toBeNull()
        ->and($request->metadata)->toBe([]);
});

test('a checkout request refuses what cannot be charged', function (array $arguments) {
    new CheckoutRequest(...$arguments);
})->throws(InvalidArgumentException::class)->with([
    'an empty reference' => [['reference' => ' ', 'amount' => 99000, 'currency' => 'COP']],
    'a zero amount' => [['reference' => 'SUB-1', 'amount' => 0, 'currency' => 'COP']],
    'a negative amount' => [['reference' => 'SUB-1', 'amount' => -5, 'currency' => 'COP']],
    'a currency that is not ISO 4217' => [['reference' => 'SUB-1', 'amount' => 99000, 'currency' => 'PESOS']],
    'an invalid email' => [['reference' => 'SUB-1', 'amount' => 99000, 'currency' => 'COP', 'customerEmail' => 'not-an-email']],
    'an invalid redirect URL' => [['reference' => 'SUB-1', 'amount' => 99000, 'currency' => 'COP', 'redirectUrl' => 'settings/subscription']],
]);

test('a successful checkout response waits for the customer to pay', function () {
    $response = CheckoutResponse::success('fake', 'SUB-1', 'https://pay.test/abc', 'abc', ['lang' => 'es']);

    expect($response->status)->toBe(PaymentStatus::Pending)
        ->and($response->toArray())->toBe([
            'provider' => 'fake',
            'reference' => 'SUB-1',
            'checkout_url' => 'https://pay.test/abc',
            'status' => 'pending',
            'checkout_id' => 'abc',
            'metadata' => ['lang' => 'es'],
        ]);
});

test('a checkout response needs a URL to send the customer to', function () {
    CheckoutResponse::success('fake', 'SUB-1', 'not a url');
})->throws(InvalidArgumentException::class);

test('a payment response reports the payment in OperaHQ\'s terms', function () {
    $payment = new PaymentResponse('fake', 'pay_1', 'SUB-1', 99000, 'cop', PaymentStatus::Approved, ['card' => 'visa']);

    expect($payment->isApproved())->toBeTrue()
        ->and($payment->toArray())->toBe([
            'provider' => 'fake',
            'payment_id' => 'pay_1',
            'reference' => 'SUB-1',
            'amount' => 99000,
            'currency' => 'COP',
            'status' => 'approved',
            'metadata' => ['card' => 'visa'],
        ]);
});

test('a payment response refuses what no provider would report', function (array $arguments) {
    new PaymentResponse(...$arguments);
})->throws(InvalidArgumentException::class)->with([
    'no payment id' => [['provider' => 'fake', 'paymentId' => '', 'reference' => 'SUB-1', 'amount' => 1, 'currency' => 'COP', 'status' => PaymentStatus::Pending]],
    'a negative amount' => [['provider' => 'fake', 'paymentId' => 'p', 'reference' => 'SUB-1', 'amount' => -1, 'currency' => 'COP', 'status' => PaymentStatus::Pending]],
    'a bad currency' => [['provider' => 'fake', 'paymentId' => 'p', 'reference' => 'SUB-1', 'amount' => 1, 'currency' => 'CO', 'status' => PaymentStatus::Pending]],
]);

test('a webhook request reads headers whatever their case', function () {
    $webhook = new WebhookRequest(['event' => 'paid'], ['X-Signature' => 'abc'], '{"event":"paid"}');

    expect($webhook->header('x-signature'))->toBe('abc')
        ->and($webhook->header('X-SIGNATURE'))->toBe('abc')
        ->and($webhook->header('missing'))->toBeNull()
        ->and($webhook->rawBody)->toBe('{"event":"paid"}');
});

test('a webhook result either carries a payment or is ignored', function () {
    $payment = new PaymentResponse('fake', 'pay_1', 'SUB-1', 99000, 'COP', PaymentStatus::Approved);

    expect(WebhookResult::forPayment('fake', $payment, 'evt_1'))
        ->isIgnored()->toBeFalse()
        ->payment->toBe($payment)
        ->eventId->toBe('evt_1')
        ->and(WebhookResult::ignored('fake', 'evt_2'))
        ->isIgnored()->toBeTrue()
        ->payment->toBeNull();
});

test('a checkout request says which taxes its amount already includes', function () {
    $request = new CheckoutRequest('SUB-1', 98890, 'COP', taxes: [new CheckoutTax(TaxType::Vat, 8990)]);

    expect($request->amount)->toBe(98890)
        ->and($request->toArray()['taxes'])->toBe([['type' => 'vat', 'amount' => 8990]]);
});

test('a checkout request refuses taxes that are not part of its amount', function (array $taxes, string $message) {
    expect(fn () => new CheckoutRequest('SUB-1', 98890, 'COP', taxes: $taxes))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'as much as the amount' => [[new CheckoutTax(TaxType::Vat, 98890)], 'cannot be included in an amount'],
    'more than the amount' => [[new CheckoutTax(TaxType::Vat, 100000)], 'cannot be included in an amount'],
    'the same tax twice' => [[new CheckoutTax(TaxType::Vat, 10), new CheckoutTax(TaxType::Vat, 10)], 'more than once'],
    'something that is not a tax' => [[['type' => 'vat', 'amount' => 8990]], 'must be a'],
    'not a list' => [['vat' => new CheckoutTax(TaxType::Vat, 8990)], 'must be a list'],
]);

test('a checkout tax is a positive amount; one not charged is left out', function (int $amount) {
    expect(fn () => new CheckoutTax(TaxType::Vat, $amount))->toThrow(InvalidArgumentException::class);
})->with([0, -1]);
