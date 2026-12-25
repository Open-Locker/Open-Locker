<?php

declare(strict_types=1);

namespace App\Services;

use App\Aggregates\GroupAggregate;
use App\Enums\Permission;
use App\Exceptions\MissingOrganizationContextException;
use App\Exceptions\OrganizationMismatchException;
use App\Models\Compartment;
use App\Models\Group;
use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use LogicException;

class GroupAccessService
{
    public function __construct(
        private readonly OrganizationContext $organizationContext,
        private readonly OrganizationMembershipService $memberships,
        private readonly AuthorizedChange $authorizedChange,
    ) {}

    /**
     * The group belongs to the given organization, or else to the context
     * organization (ADR-0067 decision 11).
     *
     * @throws MissingOrganizationContextException
     */
    public function createGroup(string $name, ?string $description = null, ?User $actor = null, ?Organization $organization = null): Group
    {
        $organization ??= $this->organizationContext->require();
        $actor = $this->requireActor($actor);
        $groupUuid = (string) Str::uuid();

        $this->authorizedChange->run(
            $actor,
            [],
            authorize: fn () => $this->ensureCanManageAccess($actor, $organization),
            change: function () use ($groupUuid, $name, $description, $actor, $organization): void {
                GroupAggregate::retrieve($groupUuid)
                    ->createGroup(
                        groupUuid: $groupUuid,
                        name: $name,
                        description: $description,
                        actorUserId: $actor->id,
                        createdAt: now(),
                        organizationId: $organization->id,
                    )
                    ->persist();
            },
        );

        // The read model is built by GroupProjector, which may run on a queue.
        // Return an in-memory model with the known id so callers do not depend
        // on the projection having completed yet.
        $group = new Group([
            'id' => $groupUuid,
            'organization_id' => $organization->id,
            'name' => $name,
            'description' => $description,
            'created_by_user_id' => $actor->id,
        ]);
        $group->id = $groupUuid;

        return $group;
    }

    public function addUser(Group $group, User $user, ?CarbonInterface $expiresAt = null, ?User $actor = null): void
    {
        $actor = $this->requireActor($actor);

        $this->authorizedChange->run(
            $actor,
            [$user],
            authorize: fn () => $this->ensureCanManageAccess($actor, $group, $user),
            change: function () use ($group, $user, $expiresAt, $actor): void {
                $this->ensureGroupIsActive($group);

                if (! $this->memberships->holdMembership($user, $group->organization_id)) {
                    throw OrganizationMismatchException::userNotMemberOfGroupOrganization();
                }

                GroupAggregate::retrieve((string) $group->id)
                    ->addUser(
                        groupUuid: (string) $group->id,
                        userId: $user->id,
                        actorUserId: $actor->id,
                        addedAt: now(),
                        expiresAt: $expiresAt,
                        organizationId: $group->organization_id,
                    )
                    ->persist();
            },
        );
    }

    /**
     * Remove the user from every group of one organization (ADR-0067
     * decision 4).
     */
    public function removeFromAllIn(Organization $organization, User $user, User $actor): void
    {
        $groups = Group::query()
            ->where('organization_id', $organization->id)
            ->whereHas('activeMembers', fn (Builder $members): Builder => $members->whereKey($user->id))
            ->orderBy('id')
            ->get();

        foreach ($groups as $group) {
            $this->removeUser($group, $user, $actor);
        }
    }

    public function removeUser(Group $group, User $user, ?User $actor = null): void
    {
        $actor = $this->requireActor($actor);

        $this->authorizedChange->run(
            $actor,
            [$user],
            authorize: fn () => $this->ensureCanManageAccess($actor, $group, $user, reducesAccess: true),
            change: function () use ($group, $user, $actor): void {
                GroupAggregate::retrieve((string) $group->id)
                    ->removeUser(
                        groupUuid: (string) $group->id,
                        userId: $user->id,
                        actorUserId: $actor->id,
                        removedAt: now(),
                        organizationId: $group->organization_id,
                    )
                    ->persist();
            },
        );
    }

    public function grantCompartmentAccess(
        Group $group,
        Compartment $compartment,
        ?CarbonInterface $expiresAt = null,
        ?string $notes = null,
        ?User $actor = null,
    ): void {
        $actor = $this->requireActor($actor);

        $this->authorizedChange->run(
            $actor,
            [],
            authorize: fn () => $this->ensureCanManageAccess($actor, $group),
            change: function () use ($group, $compartment, $expiresAt, $notes, $actor): void {
                $this->ensureGroupIsActive($group);

                if ((int) $compartment->organization_id !== (int) $group->organization_id) {
                    throw OrganizationMismatchException::compartmentOfAnotherOrganizationThanGroup();
                }

                GroupAggregate::retrieve((string) $group->id)
                    ->grantCompartmentAccess(
                        groupUuid: (string) $group->id,
                        compartmentUuid: (string) $compartment->id,
                        actorUserId: $actor->id,
                        grantedAt: now(),
                        expiresAt: $expiresAt,
                        notes: $notes,
                        organizationId: $group->organization_id,
                    )
                    ->persist();
            },
        );
    }

    public function revokeCompartmentAccess(Group $group, Compartment $compartment, ?User $actor = null): void
    {
        $actor = $this->requireActor($actor);

        $this->authorizedChange->run(
            $actor,
            [],
            authorize: fn () => $this->ensureCanManageAccess($actor, $group),
            change: function () use ($group, $compartment, $actor): void {
                GroupAggregate::retrieve((string) $group->id)
                    ->revokeCompartmentAccess(
                        groupUuid: (string) $group->id,
                        compartmentUuid: (string) $compartment->id,
                        actorUserId: $actor->id,
                        revokedAt: now(),
                        organizationId: $group->organization_id,
                    )
                    ->persist();
            },
        );
    }

    /**
     * Archive a group (event-sourced, not a hard delete — #106).
     * Ends effective access derived from this group; existing `group_user` /
     * `group_compartment_accesses` rows are left as-is (GroupProjector simply
     * stops counting an archived group as a source), preserving full history.
     */
    public function archiveGroup(Group $group, ?User $actor = null): void
    {
        $actor = $this->requireActor($actor);

        $this->authorizedChange->run(
            $actor,
            [],
            authorize: fn () => $this->ensureCanManageAccess($actor, $group),
            change: function () use ($group, $actor): void {
                if ($group->isArchived()) {
                    return;
                }

                GroupAggregate::retrieve((string) $group->id)
                    ->archive(
                        groupUuid: (string) $group->id,
                        actorUserId: $actor->id,
                        archivedAt: now(),
                        organizationId: $group->organization_id,
                    )
                    ->persist();
            },
        );
    }

    private function ensureGroupIsActive(Group $group): void
    {
        if ($group->isArchived()) {
            throw new LogicException('Archived groups cannot receive new members or access grants.');
        }
    }

    /**
     * @param  Group|Organization  $owner  The group, or the organization of a
     *                                     new group. ADR-0067 decision 11: the
     *                                     permission of its organization counts.
     * @param  User|null  $target  The user being added or removed, when the
     *                             operation concerns a specific member.
     * @param  bool  $reducesAccess  The operation removes the target.
     *
     * @throws AuthorizationException
     */
    private function ensureCanManageAccess(User $actor, Group|Organization $owner, ?User $target = null, bool $reducesAccess = false): void
    {
        throw_unless(
            $actor->can(Permission::GroupsManage->value, $owner),
            AuthorizationException::class,
            'Only admins can manage groups and group access.'
        );

        // ADR-0022: a manager may view admin accounts but not change their
        // access. A group holding compartment access makes its members'
        // access equal to a direct grant, so membership is the same decision
        // and carries the same restriction.
        throw_unless(
            $target === null || $actor->mayActOnAdminAccountOf($target, $reducesAccess ? $this->organizationIdOf($owner) : null),
            AuthorizationException::class,
            'You are not allowed to change group membership for admin users.'
        );
    }

    private function organizationIdOf(Group|Organization $owner): int
    {
        return $owner instanceof Group ? $owner->organization_id : $owner->id;
    }

    /**
     * @throws AuthorizationException
     */
    private function requireActor(?User $actor): User
    {
        $actor ??= Auth::user();

        throw_unless($actor instanceof User, AuthorizationException::class, 'Only admins can manage groups and group access.');

        return $actor;
    }
}
