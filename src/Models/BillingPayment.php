<?php

namespace Midariadev\Multitenant\Models;

use Midariadev\Multitenant\Billing\Data\CheckoutTax;
use Midariadev\Multitenant\Billing\Enums\PaymentStatus;
use Midariadev\Multitenant\Billing\Enums\TaxType;
use Midariadev\Multitenant\Enums\ChargeTaxRegime;
use Midariadev\Multitenant\Enums\SubscriptionInterval;
use Midariadev\Multitenant\Support\Billing\ChargeQuote;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * One attempt to collect money for a subscription, in the application's terms.
 *
 * `reference` is ours and exists before any provider is called; the
 * provider's own id arrives later. Rows are written through
 * `Midariadev\Multitenant\Actions\Billing\CreateBillingPayment`,
 * `Midariadev\Multitenant\Actions\Billing\ApplyBillingPaymentUpdate`,
 * `Midariadev\Multitenant\Actions\Billing\SettleBillingPayment` (which stamps `applied_at`)
 * and, when the provider cannot open the checkout,
 * `Midariadev\Multitenant\Actions\Billing\StartSubscriptionCheckout` — never edited by hand:
 * that is where the status rules live.
 *
 * `pending_key` names the period a pending payment is an attempt at
 * (`Subscription::nextPeriodKey()`), and only while it is Pending: a unique
 * index lets one pending payment hold it, and the model drops it the moment
 * the status moves on, so a declined, cancelled or failed attempt never
 * stands in the way of the next one.
 *
 * Approved says the money was taken; `applied_at` says it bought a period.
 * An approved payment without it was charged for a period another
 * activation had already paid — two checkouts paid for the same month — and
 * is owed back (`isRefundDue()`).
 *
 * What it bought — `plan_id` and `interval` — is a column, as are the amount,
 * currency, provider, ids and status: those are the facts activation and
 * reconciliation rely on. `metadata` is only what else the checkout or the
 * provider said, for people reading it; no decision is ever taken from it.
 *
 * `amount` is the total the provider collects — taxes included — and the one
 * every report is checked against. What it is made of is kept beside it, as
 * `SubscriptionCharge` worked it out when the attempt was opened: the plan's
 * price before taxes (`base_amount`), the VAT on it (`tax_amount`) and the
 * tax decision it was charged by (`tax_regime`, `tax_rate_basis_points`,
 * `tax_version`). A payment opened before taxes were worked out has none of
 * them, and is never given one.
 *
 * Platform data with no business_id: it is reached through its subscription.
 *
 * @property string $id
 * @property string $subscription_id
 * @property string $plan_id
 * @property SubscriptionInterval $interval
 * @property string $provider
 * @property string|null $provider_payment_id
 * @property string $reference
 * @property string|null $pending_key
 * @property int $amount
 * @property int|null $base_amount
 * @property int|null $tax_amount
 * @property ChargeTaxRegime|null $tax_regime
 * @property int|null $tax_rate_basis_points
 * @property string|null $tax_version
 * @property string $currency
 * @property PaymentStatus $status
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $paid_at
 * @property Carbon|null $applied_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Subscription $subscription
 * @property-read Plan $plan
 */
#[Fillable(['subscription_id', 'plan_id', 'interval', 'provider', 'provider_payment_id', 'reference', 'pending_key', 'amount', 'base_amount', 'tax_amount', 'tax_regime', 'tax_rate_basis_points', 'tax_version', 'currency', 'status', 'metadata', 'paid_at'])]
class BillingPayment extends Model
{
    use HasUlids;

    /**
     * Only a pending payment holds its period: whatever moves it out of
     * Pending — a report, a failed checkout — frees the key in the same save.
     */
    protected static function booted(): void
    {
        static::saving(function (BillingPayment $payment): void {
            if ($payment->status !== PaymentStatus::Pending) {
                $payment->pending_key = null;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'base_amount' => 'integer',
            'tax_amount' => 'integer',
            'tax_regime' => ChargeTaxRegime::class,
            'tax_rate_basis_points' => 'integer',
            'interval' => SubscriptionInterval::class,
            'status' => PaymentStatus::class,
            'metadata' => 'array',
            'paid_at' => 'datetime',
            'applied_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Subscription, $this>
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /**
     * The plan this payment charged for, whatever the subscription is on now.
     *
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * The time this payment bought. Written when the payment is applied
     * (`ActivateSubscription`); none for one that bought nothing (refund due)
     * or was applied before coverages were kept.
     *
     * @return HasOne<SubscriptionCoverage, $this>
     */
    public function coverage(): HasOne
    {
        return $this->hasOne(SubscriptionCoverage::class);
    }

    /**
     * The provider took the money, but the period it paid for had already
     * been bought, so nothing was given for it.
     */
    public function isRefundDue(): bool
    {
        return $this->status === PaymentStatus::Approved && $this->applied_at === null;
    }

    /**
     * The taxes its total includes, as they were charged: what the checkout
     * tells the provider, read back from the row so that a reused attempt
     * says exactly what it said the first time.
     *
     * @return list<CheckoutTax>
     */
    public function checkoutTaxes(): array
    {
        return $this->tax_regime === ChargeTaxRegime::Vat && $this->tax_amount !== null && $this->tax_amount > 0
            ? [new CheckoutTax(TaxType::Vat, $this->tax_amount)]
            : [];
    }

    /**
     * Whether it charges exactly what the quote does, under the same tax
     * decision. A payment opened before taxes were worked out never does.
     */
    public function chargesAsQuoted(ChargeQuote $quote): bool
    {
        return $this->base_amount === $quote->base
            && $this->tax_amount === $quote->taxAmount()
            && $this->amount === $quote->total
            && $this->currency === $quote->currency
            && $this->tax_regime === $quote->regime
            && $this->tax_rate_basis_points === $quote->rateBasisPoints
            && $this->tax_version === $quote->taxVersion;
    }

    public static function byReference(string $reference): ?self
    {
        return static::query()->where('reference', $reference)->first();
    }

    /**
     * The payment a provider knows by this id. Ids are only unique within
     * their provider, so both are needed.
     */
    public static function byProviderPayment(string $provider, string $providerPaymentId): ?self
    {
        return static::query()
            ->where('provider', $provider)
            ->where('provider_payment_id', $providerPaymentId)
            ->first();
    }
}
