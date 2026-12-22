<?php

declare(strict_types=1);

namespace App\Projectors;

use App\Models\Group;
use App\Models\GroupCompartmentAccess;
use App\Models\Organization;
use App\Models\UserGroupCompartmentAccess;
use App\StorableEvents\GroupArchived;
use App\StorableEvents\GroupCompartmentAccessGranted;
use App\StorableEvents\GroupCompartmentAccessRevoked;
use App\StorableEvents\GroupCreated;
use App\StorableEvents\UserAddedToGroup;
use App\StorableEvents\UserRemovedFromGroup;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * ADR-0067 decision 8: never reads the organization context or the
 * membership. Outside its own tables, it reads only organization_id of
 * compartments and the id of the default organization, which never change.
 * Events from before #489 have no organizationId: a group then belongs to
 * the default organization, and a membership or a grant to the organization
 * of its group.
 *
 * The projector does not check the membership of the user. Old group events
 * come before the membership events, and the read paths check the
 * membership (CompartmentAccessService).
 */
class GroupProjector extends Projector
{
    public function onGroupCreated(GroupCreated $event): void
    {
        Group::query()->updateOrCreate(
            ['id' => $event->groupUuid],
            [
                'organization_id' => $event->organizationId
                    ?? DB::table('organizations')->where('slug', Organization::DEFAULT_SLUG)->value('id'),
                'name' => $event->name,
                'description' => $event->description,
                'created_by_user_id' => $event->actorUserId,
            ]
        );
    }

    public function onUserAddedToGroup(UserAddedToGroup $event): void
    {
        $organizationId = $this->organizationOfGroup($event->groupUuid, $event->organizationId);

        // The composite foreign key needs the group in the same organization.
        if ($organizationId === null) {
            return;
        }

        $expiresAt = $event->expiresAt ? Date::parse($event->expiresAt) : null;

        DB::table('group_user')->updateOrInsert(
            ['group_id' => $event->groupUuid, 'user_id' => $event->userId],
            [
                'organization_id' => $organizationId,
                'added_at' => Date::parse($event->addedAt),
                'added_by_user_id' => $event->actorUserId,
                'expires_at' => $expiresAt,
                'revoked_at' => null,
                'removed_by_user_id' => null,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        $this->recomputeGroup($event->groupUuid);
    }

    public function onUserRemovedFromGroup(UserRemovedFromGroup $event): void
    {
        DB::table('group_user')
            ->where('group_id', $event->groupUuid)
            ->where('user_id', $event->userId)
            ->update([
                'revoked_at' => Date::parse($event->removedAt),
                'removed_by_user_id' => $event->actorUserId,
                'updated_at' => now(),
            ]);

        $this->recomputeGroup($event->groupUuid);
    }

    public function onGroupCompartmentAccessGranted(GroupCompartmentAccessGranted $event): void
    {
        $organizationId = $this->organizationOfGroup($event->groupUuid, $event->organizationId);

        // Old events can grant a compartment of another organization than the
        // group. The composite foreign keys refuse such a grant, and the #489
        // migration deleted it. Groups and compartments never change their
        // organization, so the live run and a replay skip the same events.
        if ($organizationId === null
            || (int) $organizationId !== (int) DB::table('compartments')->where('id', $event->compartmentUuid)->value('organization_id')) {
            return;
        }

        GroupCompartmentAccess::query()->updateOrCreate(
            [
                'group_id' => $event->groupUuid,
                'compartment_id' => $event->compartmentUuid,
            ],
            [
                'organization_id' => $organizationId,
                'granted_at' => Date::parse($event->grantedAt),
                'granted_by_user_id' => $event->actorUserId,
                'expires_at' => $event->expiresAt ? Date::parse($event->expiresAt) : null,
                'revoked_at' => null,
                'revoked_by_user_id' => null,
                'notes' => $event->notes,
            ]
        );

        $this->recomputeGroup($event->groupUuid);
    }

    public function onGroupCompartmentAccessRevoked(GroupCompartmentAccessRevoked $event): void
    {
        GroupCompartmentAccess::query()
            ->where('group_id', $event->groupUuid)
            ->where('compartment_id', $event->compartmentUuid)
            ->update([
                'revoked_at' => Date::parse($event->revokedAt),
                'revoked_by_user_id' => $event->actorUserId,
            ]);

        $this->recomputeGroup($event->groupUuid);
    }

    public function onGroupArchived(GroupArchived $event): void
    {
        Group::query()
            ->where('id', $event->groupUuid)
            ->update([
                'archived_at' => Date::parse($event->archivedAt),
                'archived_by_user_id' => $event->actorUserId,
            ]);

        // Archived groups no longer contribute to effective access (enforced in
        // recomputePair()'s join below), so this retracts any derived access
        // that had no other source — same union-survives-if-another-group-
        // still-grants-it behavior as revoking membership/grants directly.
        $this->recomputeGroup($event->groupUuid);
    }

    /**
     * The organization of a membership or a grant: the one of the event, if it
     * matches the group, or the one of the group for old events. Null if the
     * group is missing or belongs to another organization.
     */
    private function organizationOfGroup(string $groupUuid, ?int $eventOrganizationId): ?int
    {
        $groupOrganizationId = DB::table('groups')->where('id', $groupUuid)->value('organization_id');

        if ($groupOrganizationId === null
            || ($eventOrganizationId !== null && $eventOrganizationId !== (int) $groupOrganizationId)) {
            return null;
        }

        return (int) $groupOrganizationId;
    }

    /**
     * Rebuild the derived effective rows touched by one group. Scoped per group
     * (not a full-table rebuild): we look only at the (user, compartment) pairs
     * this group could contribute now, plus the pairs it contributed before, and
     * recompute each from scratch across ALL groups so the union stays correct
     * and the unique(user_id, compartment_id) constraint always holds.
     */
    private function recomputeGroup(string $groupUuid): void
    {
        DB::transaction(function () use ($groupUuid): void {
            $now = now();

            // Active members of this group, with their membership expiry.
            $members = DB::table('group_user')
                ->where('group_id', $groupUuid)
                ->whereNull('revoked_at')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
                ->pluck('user_id')
                ->all();

            // Active compartment grants of this group.
            $compartmentIds = GroupCompartmentAccess::query()
                ->where('group_id', $groupUuid)
                ->active()
                ->pluck('compartment_id')
                ->all();

            // Pairs this group could contribute now.
            $touched = [];
            foreach ($members as $userId) {
                foreach ($compartmentIds as $compartmentId) {
                    $touched["{$userId}|{$compartmentId}"] = [(int) $userId, (string) $compartmentId];
                }
            }

            // Plus pairs this group contributed before (so removals are cleaned up).
            UserGroupCompartmentAccess::query()
                ->where('group_id', $groupUuid)
                ->get(['user_id', 'compartment_id'])
                ->each(function (UserGroupCompartmentAccess $row) use (&$touched): void {
                    $touched["{$row->user_id}|{$row->compartment_id}"] = [(int) $row->user_id, (string) $row->compartment_id];
                });

            foreach ($touched as [$userId, $compartmentId]) {
                $this->recomputePair($userId, $compartmentId, $now);
            }
        });
    }

    /**
     * Recompute one (user, compartment) effective row from every group that
     * grants it. Access if any group grants it; effective expiry is the most
     * permissive (null = never expires wins, otherwise the latest expiry).
     */
    private function recomputePair(int $userId, string $compartmentId, CarbonInterface $now): void
    {
        // Per contributing group, the path expiry = earliest of membership and grant expiry.
        // An archived group never contributes a path, even if its membership/grant
        // rows are still individually "active" (unrevoked, unexpired) — archiving
        // ends effective access without touching those rows (see GroupArchived).
        $paths = DB::table('group_user as gu')
            ->join('group_compartment_accesses as gca', 'gca.group_id', '=', 'gu.group_id')
            ->join('groups', 'groups.id', '=', 'gu.group_id')
            ->where('gu.user_id', $userId)
            ->where('gca.compartment_id', $compartmentId)
            ->whereNull('groups.archived_at')
            ->whereNull('gu.revoked_at')
            ->where(fn ($q) => $q->whereNull('gu.expires_at')->orWhere('gu.expires_at', '>', $now))
            ->whereNull('gca.revoked_at')
            ->where(fn ($q) => $q->whereNull('gca.expires_at')->orWhere('gca.expires_at', '>', $now))
            ->get(['gu.group_id', 'gu.expires_at as member_expires_at', 'gca.expires_at as grant_expires_at']);

        if ($paths->isEmpty()) {
            UserGroupCompartmentAccess::query()
                ->where('user_id', $userId)
                ->where('compartment_id', $compartmentId)
                ->delete();

            return;
        }

        $effectiveExpiry = null;       // null beats any concrete date (most permissive)
        $unlimited = false;
        $winningGroupId = null;

        foreach ($paths as $path) {
            $pathExpiry = $this->earliest(
                $path->member_expires_at ? Date::parse($path->member_expires_at) : null,
                $path->grant_expires_at ? Date::parse($path->grant_expires_at) : null,
            );

            if ($pathExpiry === null) {
                $unlimited = true;
                $winningGroupId = $path->group_id;
                break;
            }

            if ($effectiveExpiry === null || $pathExpiry->greaterThan($effectiveExpiry)) {
                $effectiveExpiry = $pathExpiry;
                $winningGroupId = $path->group_id;
            }
        }

        UserGroupCompartmentAccess::query()->updateOrCreate(
            ['user_id' => $userId, 'compartment_id' => $compartmentId],
            [
                'group_id' => $winningGroupId,
                'expires_at' => $unlimited ? null : $effectiveExpiry,
            ]
        );
    }

    private function earliest(?CarbonInterface $a, ?CarbonInterface $b): ?CarbonInterface
    {
        if ($a === null) {
            return $b;
        }

        if ($b === null) {
            return $a;
        }

        return $a->lessThan($b) ? $a : $b;
    }
}
