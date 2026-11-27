<?php

declare(strict_types=1);

namespace Midariadev\Multitenant\Support\Billing;

use Midariadev\Multitenant\Models\Business;
use Midariadev\Multitenant\Models\BusinessInvitation;
use Midariadev\Multitenant\Models\Subscription;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * How many people a business's plan lets work in it (`plans.max_users`), and the
 * one place that refuses somebody joining past it.
 *
 * A seat is an active membership, the owner's included — what the
 * subscription page has always counted. An invitation that has not expired
 * holds a seat too, so a business cannot hand out more invitations than it has
 * room for: inviting needs room for every member and every live invitation.
 * Taking an invitation up needs room among the members only — it was already
 * counted when it was sent. An expired invitation holds nothing, and renewing
 * it asks for its seat again; a revoked one is gone.
 *
 * Every way into a business — inviting, renewing an invitation, taking one up,
 * signing up from one — locks the business's row first (`lock()`), so two of them
 * racing for the last seat queue there and only one gets it.
 *
 * A business whose plan holds fewer seats than it has members (it moved to a
 * smaller plan) keeps everybody: nobody is retired for it. It only cannot
 * take anybody else in until it is back within its plan.
 *
 * A business with no subscription, or one left without a plan, has no limit
 * anybody can read. Every business opens with both (`CreateBusiness`), so that is data
 * corruption, and joining it fails closed: nobody is let in past a limit
 * nobody knows, the person is told to contact support and a warning names the
 * business to put right. Only joining stops — the members it has keep working and
 * writing (`EnsureSubscriptionAllowsWrites` still fails open for them).
 */
final class BusinessSeats
{
    /**
     * The business's row, locked until the surrounding transaction ends.
     */
    public function lock(Business $business): Business
    {
        return Business::query()->whereKey($business->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * @return array{limit: int|null, active: int, held: int}
     */
    public function usage(Business $business, ?BusinessInvitation $except = null): array
    {
        return [
            'limit' => $this->limitOf($business),
            'active' => $business->members()->where('is_active', true)->count(),
            'held' => $business->invitations()
                ->where('expires_at', '>', now())
                ->when($except !== null, fn ($query) => $query->whereKeyNot($except->getKey()))
                ->count(),
        ];
    }

    /**
     * Refuse an invitation — new, or renewed (`$renewing`) — the plan has no
     * seat left for. Call it with the business locked.
     *
     * @throws ValidationException
     */
    public function guardInvitation(Business $business, ?BusinessInvitation $renewing = null): void
    {
        $usage = $this->usage($business, $renewing);
        $this->guardKnownLimit($business, $usage['limit'], 'email', $renewing === null ? 'invitation' : 'renewal');

        if ($usage['limit'] <= $usage['active'] + $usage['held']) {
            throw ValidationException::withMessages([
                'email' => $usage['active'] >= $usage['limit']
                    ? __('Your plan includes up to :limit users and the business already has :active. Remove somebody or change plan to invite more.', ['limit' => $usage['limit'], 'active' => $usage['active']])
                    : __('Your plan includes up to :limit users, counting the invitations still pending. Revoke one or change plan to invite more.', ['limit' => $usage['limit']]),
            ]);
        }
    }

    /**
     * Refuse taking up an invitation when the business has no seat left for it.
     * Call it with the business locked.
     *
     * @throws ValidationException
     */
    public function guardAcceptance(Business $business): void
    {
        $usage = $this->usage($business);
        $this->guardKnownLimit($business, $usage['limit'], 'invitation', 'acceptance');

        if ($usage['active'] >= $usage['limit']) {
            throw ValidationException::withMessages([
                'invitation' => __('This business has reached the number of users its plan includes. Ask whoever invited you to make room.'),
            ]);
        }
    }

    /**
     * Refuse joining a business whose plan cannot be read, and say which business.
     *
     * @phpstan-assert int $limit
     *
     * @throws ValidationException
     */
    private function guardKnownLimit(Business $business, ?int $limit, string $field, string $operation): void
    {
        if ($limit !== null) {
            return;
        }

        Log::warning('A business has no subscription or plan, so nobody can join it until it is put right.', [
            'business_id' => $business->getKey(),
            'operation' => $operation,
        ]);

        throw ValidationException::withMessages([
            $field => __('We could not conbusiness the plan of this business, so nobody can join it for now. Please contact support.'),
        ]);
    }

    private function limitOf(Business $business): ?int
    {
        return Subscription::query()->where('business_id', $business->getKey())->with('plan')->first()?->plan?->max_users;
    }
}
