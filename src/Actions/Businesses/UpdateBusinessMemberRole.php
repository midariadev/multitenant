<?php

declare(strict_types=1);

namespace Midariadev\Multitenant\Actions\Businesses;

use Midariadev\Multitenant\Enums\BusinessRole;
use Midariadev\Multitenant\Models\BusinessMember;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Changes what a member may do inside the business. Ownership is not handed over
 * this way, and nobody edits their own role.
 */
class UpdateBusinessMemberRole
{
    public function handle(BusinessMember $member, Model $actor, BusinessRole $role): BusinessMember
    {
        $this->guardAgainstOwnerRole($role);
        $this->guardAgainstEditingOwner($member);
        $this->guardAgainstEditingSelf($member, $actor);

        $member->update(['role' => $role]);

        return $member;
    }

    private function guardAgainstOwnerRole(BusinessRole $role): void
    {
        if ($role === BusinessRole::Owner) {
            throw ValidationException::withMessages([
                'role' => __('A business can only have one owner.'),
            ]);
        }
    }

    private function guardAgainstEditingOwner(BusinessMember $member): void
    {
        if ($member->role === BusinessRole::Owner) {
            throw ValidationException::withMessages([
                'role' => __('The business owner role cannot be changed.'),
            ]);
        }
    }

    private function guardAgainstEditingSelf(BusinessMember $member, Model $actor): void
    {
        if ($member->user_id === $actor->getKey()) {
            throw ValidationException::withMessages([
                'role' => __('You cannot change your own role.'),
            ]);
        }
    }
}
