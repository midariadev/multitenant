<?php

use Illuminate\Support\Facades\Route;
use Midariadev\Multitenant\Http\Controllers\Billing\SubscriptionController;
use Midariadev\Multitenant\Http\Controllers\BusinessInvitationController;

Route::middleware(['web', 'auth:'.config('multitenant.guard')])
    ->prefix('multitenant')
    ->name('multitenant.')
    ->group(function (): void {
        Route::get('invitations/{token}', [BusinessInvitationController::class, 'show'])->name('invitations.show');
        Route::post('invitations/{token}', [BusinessInvitationController::class, 'accept'])->name('invitations.accept');

        Route::middleware('multitenant.business')->group(function (): void {
            Route::get('subscription', [SubscriptionController::class, 'show'])->name('subscription.show');
            Route::post('subscription/checkout', [SubscriptionController::class, 'checkout'])->name('subscription.checkout');
            Route::get('subscription/payments', [SubscriptionController::class, 'payments'])->name('payments.index');
            Route::get('subscription/payments/{payment}', [SubscriptionController::class, 'payment'])->name('payments.show');
        });
    });
