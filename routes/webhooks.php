<?php

use Midariadev\Multitenant\Http\Controllers\Billing\PolarWebhookController;
use Midariadev\Multitenant\Http\Controllers\Billing\WompiWebhookController;
use Illuminate\Support\Facades\Route;

/*
| Endpoints a payment provider calls, server to server. They are registered
| outside the `web` group on purpose: no session, no cookies, no CSRF token —
| a provider has none of them, and what authenticates the request is the
| signature its driver verifies.
*/

Route::post('multitenant/billing/webhooks/wompi', [WompiWebhookController::class, 'store'])->name('multitenant.billing.webhooks.wompi');

Route::post('multitenant/billing/webhooks/polar', [PolarWebhookController::class, 'store'])->name('multitenant.billing.webhooks.polar');
