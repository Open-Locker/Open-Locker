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

        // The user memoizes the memberships (User::organizationRoles()).
        $user->flushPermissionCache();
        $user->unsetRelation('organizations');
    }
}
