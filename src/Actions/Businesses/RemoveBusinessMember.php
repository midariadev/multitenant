<?php

declare(strict_types=1);

namespace Midariadev\Multitenant\Actions\Businesses;

use Midariadev\Multitenant\Enums\BusinessRole;
use Midariadev\Multitenant\Models\BusinessMember;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Removes somebody from a business. Clearing their active business matters as much as
 * retiring the membership: BusinessScope reads `current_business_id`, so a stale
 * pointer would keep handing them the business's data.
 *
 * The membership is retired (`is_active = false`), never deleted: the time the
 * person tracked, the work they did and the trail they left are the business's
 * history, and the business keeps correcting that history after they leave.
 * Inviting them back reactivates the same row.
 */
class RemoveBusinessMember
{
    public function handle(BusinessMember $member, Model $actor): void
    {
        DB::transaction(function () use ($member, $actor): void {
            $this->guardAgainstRemovingOwner($member);
            $this->guardAgainstRemovingSelf($member, $actor);

            app(config('multitenant.user_model'))->newQuery()
                ->whereKey($member->user_id)
                ->where('current_business_id', $member->business_id)
                ->update(['current_business_id' => null]);

            $member->update(['is_active' => false]);
        });
    }

    private function guardAgainstRemovingOwner(BusinessMember $member): void
    {
        if ($member->role === BusinessRole::Owner) {
            throw ValidationException::withMessages([
                'member' => __('The business owner cannot be removed.'),
            ]);
        }
    }

    private function guardAgainstRemovingSelf(BusinessMember $member, Model $actor): void
    {
        if ($member->user_id === $actor->getKey()) {
            throw ValidationException::withMessages([
                'member' => __('You cannot remove yourself from the business.'),
            ]);
        }
    }
}
