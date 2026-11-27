<?php

declare(strict_types=1);

namespace Midariadev\Multitenant\Actions\Businesses;

use Midariadev\Multitenant\Models\BusinessInvitation;
use Illuminate\Database\Eloquent\Model;
use Midariadev\Multitenant\Support\Billing\BusinessSeats;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Turns an invitation into a membership for the account with the matching email.
 *
 * Joining takes one of the plan's seats (`BusinessSeats`). The business is locked
 * before the invitation — the order inviting and renewing lock them in — so
 * two people taking up the last seat at once cannot both get it.
 */
class AcceptBusinessInvitation
{
    public function __construct(
        private BusinessSeats $seats,
    ) {}

    public function handle(BusinessInvitation $invitation, Model $user): void
    {
        DB::transaction(function () use ($invitation, $user): void {
            $business = $invitation->business()->first();
            $business = $business === null ? null : $this->seats->lock($business);

            $token = $invitation->token;
            $invitation = $business === null ? null : BusinessInvitation::query()
                ->lockForUpdate()
                ->find($invitation->id);

            if ($business === null || $invitation === null || $invitation->token !== $token) {
                throw ValidationException::withMessages([
                    'invitation' => __('This invitation is no longer available.'),
                ]);
            }

            $this->guardAgainstExpiredInvitation($invitation);
            $user = $user->newQuery()->lockForUpdate()->findOrFail($user->getKey());
            $this->guardAgainstMismatchedEmail($invitation, $user);
            $this->guardAgainstExistingBusiness($user);
            $this->seats->guardAcceptance($business);

            // Somebody coming back takes up the membership they left, so their
            // history stays under one row.
            $user->memberships()->updateOrCreate(
                ['business_id' => $invitation->business_id],
                ['role' => $invitation->role, 'is_active' => true],
            );

            $user->forceFill([
                'current_business_id' => $invitation->business_id,
            ])->save();

            $invitation->delete();
        });

        $user->refresh();
    }

    private function guardAgainstExpiredInvitation(BusinessInvitation $invitation): void
    {
        if ($invitation->hasExpired()) {
            throw ValidationException::withMessages([
                'invitation' => __('This invitation has expired.'),
            ]);
        }
    }

    private function guardAgainstMismatchedEmail(BusinessInvitation $invitation, Model $user): void
    {
        if (Str::lower($user->email) !== Str::lower($invitation->email)) {
            throw ValidationException::withMessages([
                'invitation' => __('This invitation was sent to a different email address.'),
            ]);
        }
    }

    private function guardAgainstExistingBusiness(Model $user): void
    {
        if (! $user->isBusinessAccountActive()) {
            throw ValidationException::withMessages([
                'account' => __('This account is inactive.'),
            ]);
        }

        if ($user->currentMembership() !== null) {
            throw ValidationException::withMessages([
                'invitation' => __('You already belong to a business.'),
            ]);
        }
    }
}
