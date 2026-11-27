<?php

use Midariadev\Multitenant\Billing\Enums\PaymentStatus;

test('payment statuses are the generic ones and nothing more', function () {
    expect(array_map(fn (PaymentStatus $status): string => $status->name, PaymentStatus::cases()))
        ->toBe(['Pending', 'Approved', 'Declined', 'Cancelled', 'Failed'])
        ->and(array_map(fn (PaymentStatus $status): string => $status->value, PaymentStatus::cases()))
        ->toBe(['pending', 'approved', 'declined', 'cancelled', 'failed']);
});

test('no payment status is named after a provider', function (PaymentStatus $status) {
    expect(strtolower($status->name))->not->toContain('wompi')->not->toContain('polar')
        ->and($status->value)->not->toContain('wompi')->not->toContain('polar');
})->with(PaymentStatus::cases());

test('only a pending payment can still change', function (PaymentStatus $status, bool $final) {
    expect($status->isFinal())->toBe($final);
})->with([
    [PaymentStatus::Pending, false],
    [PaymentStatus::Approved, true],
    [PaymentStatus::Declined, true],
    [PaymentStatus::Cancelled, true],
    [PaymentStatus::Failed, true],
]);

test('only a pending payment moves, and only to another status', function (PaymentStatus $from, PaymentStatus $to) {
    expect($from->canTransitionTo($to))->toBe($from === PaymentStatus::Pending && $to !== PaymentStatus::Pending);
})->with(function () {
    foreach (PaymentStatus::cases() as $from) {
        foreach (PaymentStatus::cases() as $to) {
            yield "{$from->value} to {$to->value}" => [$from, $to];
        }
    }
});
