<?php

declare(strict_types=1);

namespace App\Aggregates;

use App\StorableEvents\GroupArchived;
use App\StorableEvents\GroupCompartmentAccessGranted;
use App\StorableEvents\GroupCompartmentAccessRevoked;
use App\StorableEvents\GroupCreated;
use App\StorableEvents\UserAddedToGroup;
use App\StorableEvents\UserRemovedFromGroup;
use Carbon\CarbonInterface;
use LogicException;

/**
 * One aggregate per group; the group's UUID is the aggregate UUID (the group is
 * itself the consistency boundary, so no derived UUID is needed).
 */
class GroupAggregate extends TransactionalAggregateRoot
{
    private bool $archived = false;

    public function createGroup(
        string $groupUuid,
        string $name,
        ?string $description,
        int $actorUserId,
        CarbonInterface $createdAt,
        ?int $organizationId = null,
    ): self {
        $this->recordThat(new GroupCreated(
            groupUuid: $groupUuid,
            name: $name,
            description: $description,
            actorUserId: $actorUserId,
            createdAt: $createdAt->toIso8601String(),
            organizationId: $organizationId,
        ));

        return $this;
    }

    public function addUser(
        string $groupUuid,
        int $userId,
        int $actorUserId,
        CarbonInterface $addedAt,
        ?CarbonInterface $expiresAt = null,
        ?int $organizationId = null,
    ): self {
        $this->ensureNotArchived();

        $this->recordThat(new UserAddedToGroup(
            groupUuid: $groupUuid,
            userId: $userId,
            actorUserId: $actorUserId,
            addedAt: $addedAt->toIso8601String(),
            expiresAt: $expiresAt?->toIso8601String(),
            organizationId: $organizationId,
        ));

        return $this;
    }

    public function removeUser(
        string $groupUuid,
        int $userId,
        ?int $actorUserId,
        CarbonInterface $removedAt,
        ?int $organizationId = null,
    ): self {
        $this->recordThat(new UserRemovedFromGroup(
            groupUuid: $groupUuid,
            userId: $userId,
            actorUserId: $actorUserId,
            removedAt: $removedAt->toIso8601String(),
            organizationId: $organizationId,
        ));

        return $this;
    }

    public function grantCompartmentAccess(
        string $groupUuid,
        string $compartmentUuid,
        int $actorUserId,
        CarbonInterface $grantedAt,
        ?CarbonInterface $expiresAt = null,
        ?string $notes = null,
        ?int $organizationId = null,
    ): self {
        $this->ensureNotArchived();

        $this->recordThat(new GroupCompartmentAccessGranted(
            groupUuid: $groupUuid,
            compartmentUuid: $compartmentUuid,
            actorUserId: $actorUserId,
            grantedAt: $grantedAt->toIso8601String(),
            expiresAt: $expiresAt?->toIso8601String(),
            notes: $notes,
            organizationId: $organizationId,
        ));

        return $this;
    }

    public function archive(
        string $groupUuid,
        int $actorUserId,
        CarbonInterface $archivedAt,
        ?int $organizationId = null,
    ): self {
        if ($this->archived) {
            return $this;
        }

        $this->recordThat(new GroupArchived(
            groupUuid: $groupUuid,
            actorUserId: $actorUserId,
            archivedAt: $archivedAt->toIso8601String(),
            organizationId: $organizationId,
        ));

        return $this;
    }

    protected function applyGroupArchived(GroupArchived $event): void
    {
        $this->archived = true;
    }

    public function revokeCompartmentAccess(
        string $groupUuid,
        string $compartmentUuid,
        ?int $actorUserId,
        CarbonInterface $revokedAt,
        ?int $organizationId = null,
    ): self {
        $this->recordThat(new GroupCompartmentAccessRevoked(
            groupUuid: $groupUuid,
            compartmentUuid: $compartmentUuid,
            actorUserId: $actorUserId,
            revokedAt: $revokedAt->toIso8601String(),
            organizationId: $organizationId,
        ));

        return $this;
    }

    private function ensureNotArchived(): void
    {
        if ($this->archived) {
            throw new LogicException('Archived groups cannot receive new members or access grants.');
        }
    }
}
