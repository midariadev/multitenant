<?php

use Illuminate\Support\Facades\Route;
use Midariadev\Multitenant\Database\Seeders\PlanSeeder;
use Midariadev\Multitenant\Enums\BusinessRole;
use Midariadev\Multitenant\Tests\Fixtures\User;

test('only a signed-in user can onboard and the new business becomes active', function () {
    $endpoint = route('multitenant.onboarding.store');
    $this->postJson($endpoint, ['name' => 'New business'])->assertUnauthorized();

    $this->seed(PlanSeeder::class);
    $user = User::forceCreate(['email' => 'owner@example.test']);
    $id = $this->actingAs($user)
        ->postJson($endpoint, ['name' => 'New business'])
        ->assertCreated()
        ->json('id');

    expect($user->fresh()->current_business_id)->toBe($id)
        ->and($user->fresh()->businessRole())->toBe(BusinessRole::Owner);

    $this->getJson(route('multitenant.subscription.show'))->assertOk();
    $this->postJson($endpoint, ['name' => 'Second business'])->assertUnprocessable();
});

test('a stale tenant is cleared and a browser without membership goes to onboarding', function () {
    $owner = User::forceCreate(['email' => 'owner@example.test']);
    $this->createBusinessFor($owner);
    $owner->currentMembership()->update(['is_active' => false]);

    Route::get('/onboarding-form', fn () => 'Onboarding')->name('host.onboarding');
    Route::getRoutes()->refreshNameLookups();
    config(['multitenant.onboarding_route' => 'host.onboarding']);

    $url = route('multitenant.subscription.show');
    $this->actingAs($owner)->get($url)->assertRedirect(route('host.onboarding'));
    $this->assertAuthenticatedAs($owner);
    expect($owner->fresh()->current_business_id)->toBeNull();

    $this->getJson($url)->assertForbidden();
});

test('a deactivated account is signed out on its next request', function () {
    $owner = User::forceCreate(['email' => 'owner@example.test']);
    $this->createBusinessFor($owner);
    $this->actingAsBusinessMember($owner);
    $owner->forceFill(['deactivated_at' => now()])->save();

    $this->getJson(route('multitenant.subscription.show'))->assertUnauthorized();
    $this->assertGuest(config('multitenant.guard'));
    expect($owner->fresh()->current_business_id)->not->toBeNull();
});
