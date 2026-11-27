<?php

namespace Midariadev\Multitenant\Models;

use Midariadev\Multitenant\Enums\BusinessRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A pending invitation to join a business. Accepting it deletes the row, so this
 * table only ever holds invitations still waiting for an answer.
 *
 * It carries no BusinessScope on purpose: the invitee resolves an invitation while
 * they still have no active business, so scoping by `current_business_id` would hide
 * the very row they are trying to accept. Reads for the team page go through
 * `$business->invitations()` instead.
 *
 * @property string $id
 * @property string $business_id
 * @property string $email
 * @property BusinessRole $role
 * @property string $token
 * @property Carbon $expires_at
 * @property int|null $invited_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['business_id', 'email', 'role', 'token', 'expires_at', 'invited_by'])]
#[Hidden(['token'])]
class BusinessInvitation extends Model
{
    use HasUlids;

    public ?string $plainToken = null;

    /**
     * How long an invitation stays valid after it is sent.
     */
    public const EXPIRES_IN_DAYS = 7;

    protected function casts(): array
    {
        return [
            'role' => BusinessRole::class,
            'expires_at' => 'datetime',
        ];
    }

    /**
     * Hash a plain token the way it is stored, so the column never holds a
     * value that would let a database leak turn into business access.
     */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * @return BelongsTo<Business, $this>
     */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(config('multitenant.user_model'), 'invited_by');
    }

    public function hasExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
