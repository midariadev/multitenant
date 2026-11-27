<?php

namespace Midariadev\Multitenant\Enums;

enum BusinessRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Manager = 'manager';
    case Accountant = 'accountant';
    case Collaborator = 'collaborator';

    /**
     * Roles a business manager may hand out. Ownership is not transferred through
     * an invitation, so it is never offered here.
     *
     * @return list<self>
     */
    public static function assignable(): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $role): bool => $role !== self::Owner,
        ));
    }

    /**
     * Whether the role may change the business identity, preferences and team.
     */
    public function managesBusiness(): bool
    {
        return in_array($this, [self::Owner, self::Admin], true);
    }

    /**
     * Whether the role may plan the operation: generating work from a playbook
     * is a planning decision, not part of executing it.
     */
    public function plansWork(): bool
    {
        return in_array($this, self::planners(), true);
    }

    /**
     * The roles that plan and review.
     *
     * @return list<self>
     */
    public static function planners(): array
    {
        return [self::Owner, self::Admin, self::Manager];
    }
}
