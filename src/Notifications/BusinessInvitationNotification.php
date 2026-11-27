<?php

namespace Midariadev\Multitenant\Notifications;

use Midariadev\Multitenant\Models\BusinessInvitation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;

/**
 * Carries the only copy of the plain invitation token that ever leaves the
 * application.
 *
 * Queued like every other mail the application sends: it goes out from inside
 * the request that created the invitation, and a slow or unreachable SMTP host
 * would otherwise hold an Octane worker for as long as it takes to fail.
 * `afterCommit` because the invitation row is written inside a transaction —
 * assigned in the constructor, since a typed property would collide with the
 * untyped one `Queueable` declares.
 *
 * It takes plain values and no Eloquent model, like every other queued mail
 * here: `SerializesModels` would re-resolve the invitation when the worker
 * picks the job up, and an invitation that was revoked in the meantime is
 * deleted outright — the job would then die with a `ModelNotFoundException`
 * and the failure would look like an infrastructure problem rather than the
 * ordinary thing that just happened. `shouldSend()` asks that question on
 * purpose instead.
 *
 * `ShouldBeEncrypted` because the payload carries the plain token, which is the
 * whole secret: the row stores only its hash so that a database leak cannot be
 * turned into business access, and leaving the plaintext readable in the queue
 * would hand back exactly what the hashing withholds.
 */
class BusinessInvitationNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        private string $businessName,
        private string $plainToken,
    ) {
        $this->afterCommit = true;
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Send only while this exact invitation is still open.
     *
     * The token is the invitation's identity: the row keeps its hash, so the
     * one this mail was written for is found by hashing it again. A revoked
     * invitation has no row, and one that was sent again has a different hash —
     * in both cases the link in this mail is already dead, and mailing it would
     * only invite somebody to click something that answers 404.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        $invitation = BusinessInvitation::query()
            ->where('token', BusinessInvitation::hashToken($this->plainToken))
            ->first();

        if ($invitation !== null && ! $invitation->hasExpired()) {
            return true;
        }

        Log::info('Business invitation mail skipped: the invitation is no longer open.', [
            'business' => $this->businessName,
            'reason' => $invitation === null ? 'revoked_or_replaced' : 'expired',
        ]);

        return false;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('You have been invited to join :business', ['business' => $this->businessName]))
            ->line(__(':business has invited you to work with them on :app.', [
                'business' => $this->businessName,
                'app' => config('app.name'),
            ]))
            ->action(
                __('Accept invitation'),
                route('multitenant.invitations.show', ['token' => $this->plainToken]),
            )
            ->line(__('This invitation expires in :days days.', [
                'days' => BusinessInvitation::EXPIRES_IN_DAYS,
            ]))
            ->line(__('If you were not expecting this invitation, you can ignore this email.'));
    }
}
