<?php

namespace Midariadev\Multitenant\Models;

use Midariadev\Multitenant\Enums\SubscriptionInterval;
use Midariadev\Multitenant\Enums\SubscriptionStatus;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * What a business is entitled to: the plan it is on and whether that plan can be
 * used right now. The subscription belongs to the business — every member shares
 * it, and it is the same row for the business's whole life: renewals move its
 * period, they never open another one.
 *
 * An active subscription is paid from `starts_at` to `ends_at`. Whether it
 * can be used is derived from `trial_ends_at` and `ends_at`, so access stops
 * the moment the period ends even if nothing ran; `billing:expire-subscriptions`
 * then stores the lapse as Expired so the status says so too.
 *
 * @property string $id
 * @property string $business_id
 * @property string|null $plan_id
 * @property SubscriptionInterval $interval
 * @property SubscriptionStatus $status
 * @property Carbon|null $starts_at
 * @property Carbon|null $trial_ends_at
 * @property Carbon|null $ends_at
 * @property Carbon|null $activated_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Plan|null $plan
 * @property-read Business $business
 * @property-read Collection<int, BillingPayment> $payments
 */
#[Fillable(['business_id', 'plan_id', 'interval', 'status', 'starts_at', 'trial_ends_at', 'ends_at', 'activated_at'])]
class Subscription extends Model
{
    use HasUlids;

    /**
     * How long a new business may work before the subscription has to be activated.
     */
    public const TRIAL_DAYS = 14;

    protected function casts(): array
    {
        return [
            'interval' => SubscriptionInterval::class,
            'status' => SubscriptionStatus::class,
            'starts_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'ends_at' => 'datetime',
            'activated_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Business, $this>
     */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * Its history, one stretch at a time (`SubscriptionPeriod`).
     *
     * @return HasMany<SubscriptionPeriod, $this>
     */
    public function periods(): HasMany
    {
        return $this->hasMany(SubscriptionPeriod::class);
    }

    /**
     * The period running now, if periods are kept for it: at most one.
     *
     * @return HasOne<SubscriptionPeriod, $this>
     */
    public function openPeriod(): HasOne
    {
        return $this->hasOne(SubscriptionPeriod::class)->whereNull('closed_at');
    }

    /**
     * The time it was granted, one grant at a time, and what paid for each
     * (`SubscriptionCoverage`).
     *
     * @return HasMany<SubscriptionCoverage, $this>
     */
    public function coverages(): HasMany
    {
        return $this->hasMany(SubscriptionCoverage::class);
    }

    /**
     * Every attempt to collect money for this subscription, whatever its
     * outcome.
     *
     * @return HasMany<BillingPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(BillingPayment::class);
    }

    public function isActive(): bool
    {
        return $this->status === SubscriptionStatus::Active;
    }

    public function isTrialing(): bool
    {
        return $this->status === SubscriptionStatus::Trialing
            && $this->trial_ends_at?->isFuture() === true;
    }

    public function hasExpiredTrial(): bool
    {
        return $this->status === SubscriptionStatus::Trialing
            && $this->trial_ends_at?->isPast() === true;
    }

    /**
     * The one answer to "can this business use what it pays for right now". Every
     * gate asks this — writing (`EnsureSubscriptionAllowsWrites`) and AI
     * (`AiAccess`) — so no feature reads the statuses on its own.
     *
     * Active and a running trial can. Past due still can: a payment that
     * failed is a grace period, not a lockout, until billing moves it on.
     * Cancelled and expired cannot, nor anything past its `ends_at`.
     */
    public function isUsable(): bool
    {
        if ($this->ends_at?->isPast() === true) {
            return false;
        }

        return match ($this->status) {
            SubscriptionStatus::Active, SubscriptionStatus::PastDue => true,
            SubscriptionStatus::Trialing => $this->isTrialing(),
            SubscriptionStatus::Cancelled, SubscriptionStatus::Expired => false,
        };
    }

    /**
     * Whether the business may pay to (re)activate this subscription: during or
     * after its trial, after a failed payment, once it has lapsed, or when an
     * active one is inside its renewal window. An active one before that is
     * already paid for, and a cancelled one was ended on purpose — reopening
     * it is a decision, not a checkout.
     */
    public function canStartCheckout(): bool
    {
        return match ($this->status) {
            SubscriptionStatus::Trialing, SubscriptionStatus::PastDue, SubscriptionStatus::Expired => true,
            SubscriptionStatus::Active => $this->renewalOpensAt()?->isFuture() === false,
            SubscriptionStatus::Cancelled => false,
        };
    }

    /**
     * When an active subscription's next period can be paid for:
     * `billing.renewal_window_days` before its `ends_at`. Null when it has no
     * end, which no activation leaves any more.
     */
    public function renewalOpensAt(): ?CarbonImmutable
    {
        if ($this->ends_at === null) {
            return null;
        }

        return CarbonImmutable::instance($this->ends_at)->subDays((int) config('multitenant-billing.renewal_window_days'));
    }

    /**
     * A paid subscription whose period is over and that nothing has renewed:
     * it can no longer be used, whatever its status still says, until
     * `billing:expire-subscriptions` stores it as Expired.
     */
    public function hasLapsed(): bool
    {
        return in_array($this->status, [SubscriptionStatus::Active, SubscriptionStatus::PastDue], true)
            && $this->ends_at?->isPast() === true;
    }

    /**
     * Which purchase a checkout opened now would be an attempt at: this
     * subscription's next period. That period only changes when one is
     * bought — each activation sets `activated_at` — so every attempt between
     * two activations is an attempt at the same period, and
     * `StartSubscriptionCheckout` lets at most one of them be pending. It is
     * the same line `wasActivatedSince()` draws when a payment settles.
     */
    public function nextPeriodKey(): string
    {
        $period = $this->activated_at === null
            ? 'first'
            : 'after-'.$this->activated_at->getTimestamp();

        return $this->id.':'.$period;
    }

    /**
     * Whether a period has been bought since `$moment` — by a payment or by
     * hand. A payment opened before the last activation was charged for a
     * period that activation already covered, so it must not buy another
     * (`SettleBillingPayment`).
     */
    public function wasActivatedSince(DateTimeInterface $moment): bool
    {
        return $this->activated_at !== null
            && $this->activated_at->getTimestamp() >= $moment->getTimestamp();
    }

    /**
     * Reading is always allowed; this is what gates changing anything.
     */
    public function allowsWrites(): bool
    {
        return $this->isUsable();
    }

    /**
     * The monthly AI period that contains `$at`, as [start, end).
     *
     * Periods run from the subscription's anniversary — `starts_at`, the
     * moment it began or was activated — not from the calendar month, so a
     * business that joined on the 20th gets a full month from the 20th. The same
     * instant always falls in the same period; a month without the anchor's
     * day (the 31st) ends on its last day.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function periodAt(?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now();
        $anchor = CarbonImmutable::parse($this->starts_at ?? $this->created_at ?? $at);

        if ($at->lessThan($anchor)) {
            return [$anchor, $anchor->addMonthsNoOverflow(1)];
        }

        $months = (int) $anchor->diffInMonths($at);
        $start = $anchor->addMonthsNoOverflow($months);

        // diffInMonths can land one off around month ends.
        while ($months > 0 && $start->greaterThan($at)) {
            $months--;
            $start = $anchor->addMonthsNoOverflow($months);
        }

        while ($start->addMonthsNoOverflow(1)->lessThanOrEqualTo($at)) {
            $months++;
            $start = $anchor->addMonthsNoOverflow($months);
        }

        return [$start, $anchor->addMonthsNoOverflow($months + 1)];
    }
}
