<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Midariadev\Multitenant\Actions\Billing\SettleBillingPayment;
use Midariadev\Multitenant\Actions\Billing\VerifySubscriptionPeriods;
use Midariadev\Multitenant\Actions\Businesses\AcceptBusinessInvitation;
use Midariadev\Multitenant\Actions\Businesses\InviteBusinessMember;
use Midariadev\Multitenant\Actions\Businesses\RemoveBusinessMember;
use Midariadev\Multitenant\Billing\Data\PaymentResponse;
use Midariadev\Multitenant\Billing\Enums\PaymentStatus;
use Midariadev\Multitenant\Database\Seeders\PlanSeeder;
use Midariadev\Multitenant\Enums\BusinessRole;
use Midariadev\Multitenant\Models\Plan;
use Midariadev\Multitenant\Tests\Fixtures\BusinessRecord;
use Midariadev\Multitenant\Tests\Fixtures\User;

test('the catalogue seeds idempotently and provisioning opens a trial', function () {
    $owner = User::forceCreate(['email' => 'owner@example.test']);
    $business = $this->createBusinessFor($owner);

    $this->seed(PlanSeeder::class);

    expect(Plan::count())->toBe(3)
        ->and(Plan::byCode('business'))->not->toBeNull()
        ->and($owner->businessRole())->toBe(BusinessRole::Owner)
        ->and($business->subscription->allowsWrites())->toBeTrue()
        ->and($business->subscription->openPeriod()->exists())->toBeTrue();
});

test('business records are isolated from guests and other tenants', function () {
    Schema::create('business_records', function (Blueprint $table): void {
        $table->id();
        $table->foreignUlid('business_id')->constrained();
    });

    $owner = User::forceCreate(['email' => 'owner@example.test']);
    $otherOwner = User::forceCreate(['email' => 'other@example.test']);
    $business = $this->createBusinessFor($owner);
    $otherBusiness = $this->createBusinessFor($otherOwner);

    expect(BusinessRecord::count())->toBe(0);

    $this->actingAsBusinessMember($owner);
    BusinessRecord::create();
    $this->actingAsBusinessMember($otherOwner);
    BusinessRecord::create();

    expect(BusinessRecord::pluck('business_id')->all())->toBe([$otherBusiness->id]);
    expect(fn () => BusinessRecord::forceCreate(['business_id' => $business->id]))
        ->toThrow(AuthorizationException::class);
});

test('an invited member can join and loses their active membership on removal', function () {
    Notification::fake();

    $owner = User::forceCreate(['email' => 'owner@example.test']);
    $member = User::forceCreate(['email' => 'member@example.test']);
    $business = $this->createBusinessFor($owner);
    $invitation = app(InviteBusinessMember::class)->handle($business, $owner, $member->email, BusinessRole::Collaborator);

    app(AcceptBusinessInvitation::class)->handle($invitation, $member);

    expect($member->currentMembership()->business_id)->toBe($business->id)
        ->and($invitation->fresh())->toBeNull();

    app(RemoveBusinessMember::class)->handle($member->currentMembership(), $owner);

    expect($member->fresh()->current_business_id)->toBeNull()
        ->and($member->fresh()->currentMembership())->toBeNull();
});

test('checkout is isolated and settling the same approval twice only grants one paid coverage', function () {
    $owner = User::forceCreate(['email' => 'owner@example.test']);
    $otherOwner = User::forceCreate(['email' => 'other@example.test']);
    $business = $this->createBusinessFor($owner);
    $this->createBusinessFor($otherOwner);
    $billing = $this->fakeMultitenantBilling();

    $this->actingAsBusinessMember($owner)
        ->postJson(route('multitenant.subscription.checkout'))
        ->assertOk()
        ->assertJsonStructure(['checkout_url']);

    $subscription = $business->subscription;
    $payment = $subscription->payments()->sole();
    $billing->assertCheckoutCreatedTimes(1, ['reference' => $payment->reference]);
    $this->getJson(route('multitenant.payments.show', $payment))->assertOk();

    $this->actingAsBusinessMember($otherOwner)
        ->getJson(route('multitenant.payments.show', $payment))
        ->assertNotFound();

    $approval = new PaymentResponse($payment->provider, 'transaction-1', $payment->reference, $payment->amount, $payment->currency, PaymentStatus::Approved);
    $settle = app(SettleBillingPayment::class);
    $settle->handle($approval);
    $settle->handle($approval);

    expect($subscription->fresh()->isActive())->toBeTrue()
        ->and($subscription->coverages()->count())->toBe(2)
        ->and(app(VerifySubscriptionPeriods::class)->handle()['errors'])->toBe([]);
});
