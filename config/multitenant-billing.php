<?php

declare(strict_types=1);

use Midariadev\Multitenant\Billing\Drivers\Polar\PolarDriver;
use Midariadev\Multitenant\Billing\Drivers\Wompi\WompiDriver;

/*
|--------------------------------------------------------------------------
| Billing
|--------------------------------------------------------------------------
|
| Two things live here: the payment providers `Midariadev\Multitenant\Billing\Facades\Billing`
| can talk to, and the commercial catalogue below them.
|
| Every amount handed to a driver is in whole units of its currency (99900
| COP, never cents): converting to the unit a provider wants is the driver's
| job, so no provider's format leaks into the rest of the application.
|
|--------------------------------------------------------------------------
| Commercial catalogue
|--------------------------------------------------------------------------
|
| The plans the application offers and what each includes. This part only seeds the
| `plans` and `plan_features` tables (`Midariadev\Multitenant\Database\Seeders\PlanSeeder`); once a
| plan exists, the database row is the source of truth, and changing a price,
| a seat limit or a feature is a data change, never a code change. The seeder
| only creates what is missing, so it never overwrites what was edited there.
|
| Prices are monthly, in whole Colombian pesos, per business and before the
| taxes that apply. What a checkout charges on top is `billing.tax` below,
| which stays `unset` — and charges nothing — until accounting decides.
| A database seeded before a price changed keeps its own rows; operators
| review and apply the catalogue there with `billing:sync-plans`.
|
*/

return [

    /*
    | The payment provider `Billing::` talks to when no driver is named. Code
    | outside `app/Billing/Drivers` never knows which one it is; each driver
    | gets its own block below, `class` included, and nothing else reads it.
    */
    'default' => env('BILLING_DRIVER', 'wompi'),

    'drivers' => [

        'wompi' => [
            'class' => WompiDriver::class,

            // pub_… opens the Web Checkout; prv_… reads transactions from the
            // server. Sandbox keys (pub_test_/prv_test_) go with the sandbox
            // API URL; the checkout URL is the same for both.
            'public_key' => env('WOMPI_PUBLIC_KEY'),
            'private_key' => env('WOMPI_PRIVATE_KEY'),

            // Signs every checkout (Desarrolladores → Secretos para integración técnica).
            'integrity_secret' => env('WOMPI_INTEGRITY_SECRET'),

            // Verifies every event Wompi sends.
            'events_secret' => env('WOMPI_EVENTS_SECRET'),

            'checkout_url' => env('WOMPI_CHECKOUT_URL', 'https://checkout.wompi.co/p/'),

            'api_url' => env('WOMPI_API_URL', 'https://production.wompi.co/v1'),

            // Seconds a call to the API may take.
            'timeout' => (int) env('WOMPI_TIMEOUT', 15),

            // Send each checkout's expiry as `expiration-time` (and sign it), so
            // a checkout the application no longer follows cannot be paid. It changes
            // the integrity signature: switch it on only after checking it
            // against the sandbox.
            'checkout_expiration' => (bool) env('WOMPI_CHECKOUT_EXPIRATION', false),

            // Whether the checkout also tells Wompi how much of its total is
            // VAT (`tax-in-cents:vat`). Wompi documents it as a breakdown of
            // `amount-in-cents`, never added to it, but neither how it shows
            // nor whether it is signed has been checked against the sandbox:
            // off, the total charged is the same and only Wompi's breakdown
            // is missing.
            'tax_breakdown' => (bool) env('WOMPI_TAX_BREAKDOWN', false),
        ],

        // Not the default: `BILLING_DRIVER=polar` switches new checkouts to
        // it. Payments already opened with Wompi keep settling through Wompi.
        'polar' => [
            'class' => PolarDriver::class,

            // An Organization Access Token with `checkouts:write` and
            // `orders:read`. Sandbox and production each have their own.
            'access_token' => env('POLAR_ACCESS_TOKEN'),

            // The secret of the webhook endpoint (`whsec_…`), as Polar shows it.
            'webhook_secret' => env('POLAR_WEBHOOK_SECRET'),

            // Sandbox unless production is chosen on purpose:
            // https://api.polar.sh/v1 takes real payments.
            'api_url' => env('POLAR_API_URL', 'https://sandbox-api.polar.sh/v1'),

            // Sent as `Polar-Version` on every call and checked on every
            // event: the webhook endpoint must be created with the same one.
            'api_version' => env('POLAR_API_VERSION', '2026-10'),

            // One one-time product per plan code, by Polar product id. The
            // price is set at checkout from the payment, never read from it.
            'products' => [
                'starter' => env('POLAR_PRODUCT_STARTER'),
                'professional' => env('POLAR_PRODUCT_PROFESSIONAL'),
                'business' => env('POLAR_PRODUCT_BUSINESS'),
            ],

            // The language of Polar's checkout page.
            'locale' => env('POLAR_CHECKOUT_LOCALE', 'es'),

            // Seconds a call to the API may take.
            'timeout' => (int) env('POLAR_TIMEOUT', 15),

            // Seconds a webhook's timestamp may be from now.
            'webhook_tolerance' => 300,
        ],

    ],

    /*
    | `billing:reconcile-pending` asks the provider about payments still
    | Pending — a safety net for a webhook that was lost or late, never a
    | replacement for it. A payment younger than `after_minutes` is left alone:
    | the customer may still be on the checkout and the webhook usually lands
    | within seconds. Each run asks about at most `limit` payments, read
    | `batch_size` rows at a time, so a backlog never turns into an unbounded
    | burst of calls to the provider. A payment whose provider id never
    | arrived is searched for by its reference only while it is younger than
    | `search_by_reference_for_hours`: past that, a checkout nobody paid stops
    | costing a request on every run.
    */
    'pending_reconciliation' => [
        'after_minutes' => 30,
        'search_by_reference_for_hours' => 72,
        'batch_size' => 50,
        'limit' => 200,

        // What is reported to the error tracker (`ReportStalledBillingPayments`).
        // A payment the provider knows about is normally settled within
        // minutes, a bank transfer within hours: a day still pending — about
        // ninety runs that kept asking — needs a person.
        'alert_pending_after_hours' => 24,
        // How long an alert about one payment, or about a failing streak,
        // silences the next one while the condition lasts.
        'alert_repeat_after_hours' => 24,
        // Runs in a row with errors before the reconciliation is said to be
        // failing: one hour at its fifteen-minute cadence, so a single
        // timeout or a short provider outage is not an alert.
        'alert_after_failing_runs' => 4,
    ],

    /*
    | `billing:reconcile-refunds` asks each provider that can give money back
    | (`ReconcilesRefunds`, Polar today) about the refunds and disputes its
    | webhooks may not have brought — a safety net, never a replacement. It
    | keeps no cursor: every hourly run reads the refunds created in the last
    | `window_days`, so one that failed is simply read again by the next run,
    | and each run also checks one in twenty-four of the approved payments of
    | the last `sweep_days`, so every one is looked at again once a day. A run
    | makes at most `max_requests` requests and stops at the first refusal of
    | the credentials or rate limit; a run that could not read its whole
    | window says so, and `alert_after_failing_runs` of those in a row are
    | reported. An order still unreadable after `alert_unreadable_after_hours`
    | is reported once a day.
    */
    'refund_reconciliation' => [
        'window_days' => 7,
        'sweep_days' => 90,
        'max_requests' => 60,
        'page_size' => 100,
        'max_errors_in_a_row' => 3,
        'alert_after_failing_runs' => 3,
        'alert_unreadable_after_hours' => 24,
    ],

    /*
    | Alerts billing writes down before it says them (`billing_alerts`). One
    | is sent right after the write it is about commits; one whose sending
    | failed is tried again by `billing:deliver-alerts` (every five minutes)
    | after a back-off that doubles up to an hour. A sender that died holding
    | one lets go after `claim_seconds`. Past `critical_after_attempts` each
    | failure is logged as critical, and one still unsent after
    | `stale_after_minutes` makes the command fail, so the cron monitor shows it.
    */
    'alerts' => [
        'batch_size' => 100,
        'claim_seconds' => 300,
        'critical_after_attempts' => 5,
        'stale_after_minutes' => 60,
    ],

    /*
    | How many days before an active subscription's `ends_at` the business may
    | pay its next period. Paying early loses nothing: the new period is
    | added to the end of the one being used (`ActivateSubscription`). Before
    | the window opens, an active subscription cannot start a checkout.
    */
    'renewal_window_days' => 7,

    /*
    | The taxes on what the application charges a business (`SubscriptionCharge`): the
    | plans' prices are before taxes, and the checkout charges the price plus
    | what this says. It is accounting's decision, not a default: `unset`
    | until they make it, and while it is `unset` — or written down wrong —
    | no checkout is opened. It is kept here, reviewed with the code, rather
    | than in the environment, so a rate is never one typo away.
    |
    | - `regime`: `vat` (VAT on top, at `vat_rate_basis_points`), `excluded`
    |   (nothing on top) or `unset`.
    | - `vat_rate_basis_points`: whole basis points, 100 being 1 %; only
    |   with `vat`.
    | - `version`: names the approval this is, and is stored on every payment
    |   charged by it.
    */
    'tax' => [
        'regime' => env('BILLING_TAX_REGIME', 'unset'),
        'vat_rate_basis_points' => env('BILLING_TAX_VAT_RATE_BASIS_POINTS', null),
        'version' => env('BILLING_TAX_VERSION', null),
    ],

    /*
    | The plan a new business's trial runs on. A trial is for trying the product,
    | so it runs on the plan that includes every AI feature.
    */
    'default_plan' => env('BILLING_DEFAULT_PLAN', 'professional'),

    /*
    | The names plans had before they were rows: `billing:activate-subscription`
    | still accepts them, and the migration moved existing subscriptions with
    | this same table.
    */
    'legacy_plans' => [
        'solo' => 'starter',
        'team' => 'professional',
    ],

    'plans' => [
        'starter' => [
            'name' => 'Starter',
            'monthly_price' => 89900,
            'currency' => 'COP',
            'max_users' => 3,
            'ai_credits' => 500,
            'ai_model_tier' => 'standard',
            'sort_order' => 1,
            'features' => [
                'works' => true,
                'playbooks' => true,
                'tax_calendar' => true,
                'automations' => true,
                'raci' => true,
                'client_portal' => true,
                'advanced_reports' => false,
                'ai_task_assistant' => true,
                'ai_client_information_review' => true,
                'ai_work_intelligence' => false,
                'ai_playbook_generator' => false,
                'ai_copilot' => true,
            ],
        ],
        'professional' => [
            'name' => 'Professional',
            'monthly_price' => 179900,
            'currency' => 'COP',
            'max_users' => 10,
            'ai_credits' => 2000,
            'ai_model_tier' => 'standard',
            'sort_order' => 2,
            'features' => [
                'works' => true,
                'playbooks' => true,
                'tax_calendar' => true,
                'automations' => true,
                'raci' => true,
                'client_portal' => true,
                'advanced_reports' => true,
                'ai_task_assistant' => true,
                'ai_client_information_review' => true,
                'ai_work_intelligence' => true,
                'ai_playbook_generator' => true,
                'ai_copilot' => true,
            ],
        ],
        'business' => [
            'name' => 'Business',
            'monthly_price' => 349900,
            'currency' => 'COP',
            'max_users' => 25,
            'ai_credits' => 6000,
            'ai_model_tier' => 'standard',
            'sort_order' => 3,
            'features' => [
                'works' => true,
                'playbooks' => true,
                'tax_calendar' => true,
                'automations' => true,
                'raci' => true,
                'client_portal' => true,
                'advanced_reports' => true,
                'ai_task_assistant' => true,
                'ai_client_information_review' => true,
                'ai_work_intelligence' => true,
                'ai_playbook_generator' => true,
                'ai_copilot' => true,
            ],
        ],
    ],

];
