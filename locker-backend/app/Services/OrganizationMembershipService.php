<?php

declare(strict_types=1);

namespace App\Services;

use App\Aggregates\OrganizationMembershipAggregate;
use App\Enums\OrganizationRole;
use App\Models\Organization;
use App\Models\User;

class OrganizationMembershipService
{
    /**
     * Idempotent: adding an existing member records nothing.
     */
    public function addMember(
        Organization $organization,
        User $user,
        ?int $actorUserId = null,
        OrganizationRole $role = OrganizationRole::Member,
    ): void {
        OrganizationMembershipAggregate::retrieve(OrganizationMembershipAggregate::aggregateUuidFor($organization->id, $user->id))
            ->addMember($organization->id, $user->id, $actorUserId, now(), $role)
            ->persist();

        $this->forgetMemberships($user);
    }

    /**
     * Change the role of an existing member. Idempotent, and records nothing
     * for a user who is not a member. It checks no rights: the caller
     * authorizes the actor.
     */
    public function changeRole(
        Organization $organization,
        User $user,
        OrganizationRole $role,
        ?int $actorUserId = null,
    ): void {
        OrganizationMembershipAggregate::retrieve(OrganizationMembershipAggregate::aggregateUuidFor($organization->id, $user->id))
            ->changeRole($organization->id, $user->id, $role, $actorUserId, now())
            ->persist();

        $this->forgetMemberships($user);
    }

    /**
     * The user memoizes the memberships (User::organizationRoles()).
     */
    private function forgetMemberships(User $user): void
    {
        $user->flushPermissionCache();
        $user->unsetRelation('organizations');
    }
}
