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
     * Record the removal of a member. Idempotent. It does not revoke the
     * access of the user and checks no rights:
     * UserAdministrationService::removeMembers() does both.
     */
    public function removeMember(Organization $organization, User $user, ?int $actorUserId = null): void
    {
        OrganizationMembershipAggregate::retrieve(OrganizationMembershipAggregate::aggregateUuidFor($organization->id, $user->id))
            ->removeMember($organization->id, $user->id, $actorUserId, now())
            ->persist();

        $this->forgetMemberships($user);
    }

    /**
     * Whether the user is a member, held until the end of the transaction. A
     * grant uses it: a removal at the same time then waits for the grant and
     * revokes it, or the grant waits and finds no member. Without the lock,
     * the grant could stay active and come back when the user joins again.
     */
    public function holdMembership(User $user, int $organizationId): bool
    {
        User::query()->whereKey($user->id)->sharedLock()->first(['id']);

        return $user->isMemberOfOrganization($organizationId);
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
