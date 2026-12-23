<?php

declare(strict_types=1);

namespace App\Aggregates;

use App\Enums\OrganizationRole;
use App\StorableEvents\UserAddedToOrganization;
use App\StorableEvents\UserOrganizationRoleChanged;
use App\StorableEvents\UserRemovedFromOrganization;
use Carbon\CarbonInterface;
use Ramsey\Uuid\Uuid;

/**
 * One aggregate per (organization, user) pair; owns that membership.
 * `actorUserId` is null for system-initiated changes (bootstrap / backfill).
 */
class OrganizationMembershipAggregate extends TransactionalAggregateRoot
{
    /** The current role, or null for a user who is not a member. */
    private ?string $role = null;

    public static function aggregateUuidFor(int $organizationId, int $userId): string
    {
        // Snapshots use UUID-typed aggregate_uuid, so we derive a stable UUIDv5.
        return Uuid::uuid5(Uuid::NAMESPACE_URL, "organization-membership:{$organizationId}:{$userId}")->toString();
    }

    public function addMember(
        int $organizationId,
        int $userId,
        ?int $actorUserId,
        CarbonInterface $joinedAt,
        OrganizationRole $role = OrganizationRole::Member,
    ): self {
        if ($this->role !== null) {
            return $this; // idempotent: already a member
        }

        $this->recordThat(new UserAddedToOrganization(
            organizationId: $organizationId,
            userId: $userId,
            actorUserId: $actorUserId,
            joinedAt: $joinedAt->toIso8601String(),
            role: $role->value,
        ));

        return $this;
    }

    /**
     * Change the role of an existing member. Records nothing when the user is
     * not a member or already has the role.
     */
    public function changeRole(
        int $organizationId,
        int $userId,
        OrganizationRole $role,
        ?int $actorUserId,
        CarbonInterface $changedAt,
    ): self {
        if ($this->role === null || $this->role === $role->value) {
            return $this;
        }

        $this->recordThat(new UserOrganizationRoleChanged(
            organizationId: $organizationId,
            userId: $userId,
            role: $role->value,
            actorUserId: $actorUserId,
            changedAt: $changedAt->toIso8601String(),
        ));

        return $this;
    }

    public function removeMember(int $organizationId, int $userId, ?int $actorUserId, CarbonInterface $removedAt): self
    {
        if ($this->role === null) {
            return $this; // idempotent: not a member
        }

        $this->recordThat(new UserRemovedFromOrganization(
            organizationId: $organizationId,
            userId: $userId,
            actorUserId: $actorUserId,
            removedAt: $removedAt->toIso8601String(),
        ));

        return $this;
    }

    protected function applyUserAddedToOrganization(UserAddedToOrganization $event): void
    {
        // Events from before memberships had a role read as member.
        $this->role = $event->role ?? OrganizationRole::Member->value;
    }

    protected function applyUserOrganizationRoleChanged(UserOrganizationRoleChanged $event): void
    {
        $this->role = $event->role;
    }

    protected function applyUserRemovedFromOrganization(UserRemovedFromOrganization $event): void
    {
        $this->role = null;
    }
}
