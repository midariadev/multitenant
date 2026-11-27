<?php

declare(strict_types=1);

namespace Midariadev\Multitenant\Actions\Businesses;

use Midariadev\Multitenant\Enums\BusinessRole;
use Midariadev\Multitenant\Models\Business;
use Midariadev\Multitenant\Models\BusinessInvitation;
use Illuminate\Database\Eloquent\Model;
use Midariadev\Multitenant\Notifications\BusinessInvitationNotification;
use Midariadev\Multitenant\Support\Billing\BusinessSeats;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Invites somebody to join a business. The plain token only ever exists here and in
 * the notification: the row stores its hash.
 *
 * A live invitation holds one of the plan's seats (`BusinessSeats`), so inviting
 * and renewing both lock the business and ask for room first.
 */
class InviteBusinessMember
{
    public function __construct(private BusinessSeats $seats) {}

    public function handle(Business $business, Model $inviter, string $email, BusinessRole $role): BusinessInvitation
    {
        $email = Str::lower(trim($email));

        $invitation = DB::transaction(function () use ($business, $inviter, $email, $role): BusinessInvitation {
            $business = $this->seats->lock($business);

            $this->guardAgainstOwnerRole($role);
            $this->guardAgainstExistingMember($business, $email);
            $this->guardAgainstUserOfAnotherBusiness($email);
            $this->guardAgainstPendingInvitation($business, $email);
            $this->seats->guardInvitation($business);

            $plainToken = Str::random(64);

            /** @var BusinessInvitation $invitation */
            $invitation = $business->invitations()->create([
                'email' => $email,
                'role' => $role,
                'token' => BusinessInvitation::hashToken($plainToken),
                'expires_at' => now()->addDays(BusinessInvitation::EXPIRES_IN_DAYS),
                'invited_by' => $inviter->getKey(),
            ]);

            $invitation->plainToken = $plainToken;

            return $invitation;
        });

        $this->notify($invitation);

        return $invitation;
    }

    /**
     * Issue a fresh token for a pending invitation and send it again, so a lost
     * or expired email can be replaced without recreating the invitation.
     */
    public function resend(BusinessInvitation $invitation): BusinessInvitation
    {
        $plainToken = Str::random(64);

        DB::transaction(function () use ($invitation, $plainToken): void {
            // Renewed, it holds a seat again — an expired one held none.
            $this->seats->guardInvitation($this->seats->lock($invitation->business), renewing: $invitation);

            $invitation->update([
                'token' => BusinessInvitation::hashToken($plainToken),
                'expires_at' => now()->addDays(BusinessInvitation::EXPIRES_IN_DAYS),
            ]);
        });

        $invitation->plainToken = $plainToken;

        $this->notify($invitation);

        return $invitation;
    }

    private function notify(BusinessInvitation $invitation): void
    {
        Notification::route('mail', $invitation->email)->notify(
            new BusinessInvitationNotification(
                $invitation->business->name,
                $invitation->plainToken,
            ),
        );
    }

    private function guardAgainstOwnerRole(BusinessRole $role): void
    {
        if ($role === BusinessRole::Owner) {
            throw ValidationException::withMessages([
                'role' => __('A business can only have one owner.'),
            ]);
        }
    }

    private function guardAgainstExistingMember(Business $business, string $email): void
    {
        // A retired membership is history, not somebody who still works here:
        // inviting them back is how they return.
        $alreadyMember = $business->members()
            ->where('is_active', true)
            ->whereHas('user', fn ($query) => $query->where('email', $email))
            ->exists();

        if ($alreadyMember) {
            throw ValidationException::withMessages([
                'email' => __('This person already belongs to your business.'),
            ]);
        }
    }

    /**
     * A user works from a single business, so somebody who already has one cannot
     * be pulled into another.
     */
    private function guardAgainstUserOfAnotherBusiness(string $email): void
    {
        $belongsElsewhere = app(config('multitenant.user_model'))->newQuery()
            ->where('email', $email)
            ->whereNotNull('current_business_id')
            ->exists();

        if ($belongsElsewhere) {
            throw ValidationException::withMessages([
                'email' => __('This person already belongs to another business.'),
            ]);
        }
    }

    private function guardAgainstPendingInvitation(Business $business, string $email): void
    {
        if ($business->invitations()->where('email', $email)->exists()) {
            throw ValidationException::withMessages([
                'email' => __('This person already has a pending invitation.'),
            ]);
        }
    }
}
