<?php

declare(strict_types=1);

namespace App\Services;

use App\Aggregates\CompartmentAccessAggregate;
use App\Aggregates\CompartmentOpenAggregate;
use App\Enums\Permission;
use App\Exceptions\OrganizationMismatchException;
use App\Models\Compartment;
use App\Models\CompartmentAccess;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserGroupCompartmentAccess;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class CompartmentAccessService
{
    public function __construct(
        private readonly TermsService $termsService,
        private readonly OrganizationMembershipService $memberships,
        private readonly AuthorizedChange $authorizedChange,
    ) {}

    public function grantAccess(
        User $user,
        Compartment $compartment,
        ?CarbonInterface $expiresAt = null,
        ?string $notes = null,
        ?User $actor = null,
    ): void {
        $actor = $this->requireActor($actor);

        $this->authorizedChange->run(
            $actor,
            [$user],
            authorize: fn () => $this->ensureCanManageAccess($actor, $user, $compartment, isGrant: true),
            change: function () use ($user, $compartment, $expiresAt, $notes, $actor): void {
                if (! $this->memberships->holdMembership($user, $compartment->organization_id)) {
                    throw OrganizationMismatchException::userNotMemberOfCompartmentOrganization();
                }

                $aggregateUuid = CompartmentAccessAggregate::aggregateUuidFor(
                    userId: $user->id,
                    compartmentUuid: (string) $compartment->id
                );

                CompartmentAccessAggregate::retrieve($aggregateUuid)
                    ->grantAccess(
                        userId: $user->id,
                        actorUserId: $actor->id,
                        compartmentUuid: (string) $compartment->id,
                        grantedAt: now(),
                        expiresAt: $expiresAt,
                        notes: $notes,
                        organizationId: $compartment->organization_id,
                    )
                    ->persist();
            },
        );
    }

    public function revokeAccess(User $user, Compartment $compartment, ?User $actor = null): void
    {
        $actor = $this->requireActor($actor);

        $this->authorizedChange->run(
            $actor,
            [$user],
            authorize: fn () => $this->ensureCanManageAccess($actor, $user, $compartment),
            change: function () use ($user, $compartment, $actor): void {
                $aggregateUuid = CompartmentAccessAggregate::aggregateUuidFor(
                    userId: $user->id,
                    compartmentUuid: (string) $compartment->id
                );

                CompartmentAccessAggregate::retrieve($aggregateUuid)
                    ->revokeAccess(
                        userId: $user->id,
                        actorUserId: $actor->id,
                        compartmentUuid: (string) $compartment->id,
                        revokedAt: now(),
                        organizationId: $compartment->organization_id,
                    )
                    ->persist();
            },
        );
    }

    /**
     * Revoke every active direct grant of the user in one organization
     * (ADR-0067 decision 4).
     */
    public function revokeAllIn(Organization $organization, User $user, User $actor): void
    {
        $grants = CompartmentAccess::query()
            ->where('user_id', $user->id)
            ->where('organization_id', $organization->id)
            ->active()
            ->with('compartment')
            ->orderBy('id')
            ->get();

        foreach ($grants as $grant) {
            /** @var Compartment $compartment */
            $compartment = $grant->compartment;

            $this->revokeAccess($user, $compartment, $actor);
        }
    }

    /**
     * Effective access: direct grant OR group-derived access.
     */
    public function hasActiveAccess(User $user, Compartment $compartment): bool
    {
        return $this->hasActiveDirectAccess($user, $compartment)
            || $this->hasActiveGroupAccess($user, $compartment);
    }

    public function hasActiveDirectAccess(User $user, Compartment $compartment): bool
    {
        return CompartmentAccess::query()
            ->where('user_id', $user->id)
            ->where('compartment_id', $compartment->id)
            ->active()
            ->exists()
            && $this->isInOrganizationOf($user, $compartment);
    }

    public function hasActiveGroupAccess(User $user, Compartment $compartment): bool
    {
        return UserGroupCompartmentAccess::query()
            ->where('user_id', $user->id)
            ->where('compartment_id', $compartment->id)
            ->active()
            ->exists()
            && $this->isInOrganizationOf($user, $compartment);
    }

    /**
     * Users with active access, direct or through a group, to any of the
     * given compartments. A grant counts only for a member of the
     * organization of its compartment (ADR-0067 decision 4).
     *
     * @param  list<mixed>  $compartmentIds
     * @return list<int>
     */
    public function userIdsWithActiveAccess(array $compartmentIds): array
    {
        $direct = CompartmentAccess::query()
            ->whereIn('compartment_id', $compartmentIds)
            ->active()
            ->tap(fn (Builder $query) => $this->onlyMembersOfTheOwningOrganization($query))
            ->pluck('user_id');

        $throughGroups = UserGroupCompartmentAccess::query()
            ->whereIn('compartment_id', $compartmentIds)
            ->active()
            ->tap(fn (Builder $query) => $this->onlyMembersOfTheOwningOrganization($query))
            ->pluck('user_id');

        return array_values(array_unique(array_map('intval', $direct->merge($throughGroups)->all())));
    }

    /**
     * The query form of isInOrganizationOf().
     *
     * @param  Builder<CompartmentAccess>|Builder<UserGroupCompartmentAccess>  $query
     */
    private function onlyMembersOfTheOwningOrganization(Builder $query): void
    {
        $grantTable = $query->getModel()->getTable();

        $query->whereHas('compartment.organization.members', function (Builder $members) use ($grantTable): void {
            $members->whereColumn('organization_user.user_id', $grantTable.'.user_id');
        });
    }

    /**
     * ADR-0067 decision 4: a grant counts only in an organization the user
     * belongs to.
     */
    private function isInOrganizationOf(User $user, Compartment $compartment): bool
    {
        return $user->isMemberOfOrganization($compartment->organization_id);
    }

    /**
     * Locker banks (with their compartments) accessible to the given user.
     *
     * Admins see every bank and all compartments. Other users see only banks
     * of their organizations that contain at least one compartment they can
     * reach, with compartments filtered to those same ones. They reach every
     * compartment of an organization they administer (ADR-0067 decision 14),
     * and elsewhere the ones granted directly or via a group. Results are
     * ordered by bank name then compartment number.
     *
     * @return Collection<int, LockerBank>
     */
    public function accessibleLockerBanksFor(User $user): Collection
    {
        $lockerBanksQuery = LockerBank::query()
            ->orderBy('name');

        if ($user->isPlatformAdmin()) {
            $lockerBanksQuery->with([
                'compartments' => fn ($query) => $query
                    ->orderBy('number'),
            ]);

            return $lockerBanksQuery->get();
        }

        $administeredOrganizationIds = $user->administeredOrganizationIds();

        $accessibleToUser = function ($query) use ($user, $administeredOrganizationIds): void {
            $query
                ->whereIn('compartments.organization_id', $administeredOrganizationIds)
                ->orWhereHas('accesses', function ($accessQuery) use ($user): void {
                    $accessQuery->where('user_id', $user->id)->active();
                })
                ->orWhereHas('userGroupAccesses', function ($groupQuery) use ($user): void {
                    $groupQuery->where('user_id', $user->id)->active();
                });
        };

        $lockerBanksQuery
            ->whereIn('organization_id', $user->organizationIds())
            ->whereHas('compartments', $accessibleToUser)
            ->with([
                'compartments' => fn ($query) => $query
                    ->where($accessibleToUser)
                    ->orderBy('number'),
            ]);

        return $lockerBanksQuery->get();
    }

    /**
     * Record an open request and authorization decision via event sourcing.
     * Platform admins are always authorized; organization admins and managers
     * in their organizations.
     *
     * `$requireAcceptedTerms` has no default: every caller has to say which
     * rule it wants, so a new one cannot skip the gate by saying nothing. Only
     * the API asks for it. Terms are accepted through the mobile app; the admin
     * panel has never applied the rule and offers no way to accept, so
     * enforcing it there would leave an admin who has just activated a new
     * version unable to open anything, with no remedy inside the panel. Email
     * verification carries no such trap and stays unconditional, as it always
     * has been.
     *
     * @return array{authorized: bool, command_id: string, reason: string|null}
     */
    public function requestOpen(User $user, Compartment $compartment, bool $requireAcceptedTerms): array
    {
        $commandId = (string) Str::uuid();
        $aggregate = CompartmentOpenAggregate::retrieve($commandId)
            ->requestOpen(
                commandId: $commandId,
                actorUserId: $user->id,
                compartmentUuid: (string) $compartment->id
            );

        // Outstanding terms and an unverified address were refused by middleware
        // before this method ran, so the attempt left no trace anywhere: not in
        // the audit log, not in the user's open history. Both are decided here
        // instead, which records the refusal as an event; the caller turns the
        // reason back into the same response the middleware used to send.
        // The order matches the old middleware order, so a user who trips both
        // still sees the terms refusal first.
        if ($requireAcceptedTerms && ! $this->termsService->hasAcceptedActiveVersion($user)) {
            $aggregate->deny(
                commandId: $commandId,
                actorUserId: $user->id,
                compartmentUuid: (string) $compartment->id,
                reason: 'terms_not_accepted'
            )->persist();

            return [
                'authorized' => false,
                'command_id' => $commandId,
                'reason' => 'terms_not_accepted',
            ];
        }

        if (! $user->hasVerifiedEmail()) {
            $aggregate->deny(
                commandId: $commandId,
                actorUserId: $user->id,
                compartmentUuid: (string) $compartment->id,
                reason: 'unverified_email'
            )->persist();

            return [
                'authorized' => false,
                'command_id' => $commandId,
                'reason' => 'unverified_email',
            ];
        }

        if ($user->isPlatformAdmin()) {
            $aggregate->authorize(
                commandId: $commandId,
                actorUserId: $user->id,
                compartmentUuid: (string) $compartment->id,
                authorizationType: 'admin_override'
            )->persist();

            return [
                'authorized' => true,
                'command_id' => $commandId,
                'reason' => null,
            ];
        }

        // Managers may open every compartment of their organizations (#95, #491),
        // recorded as a distinct authorization type for audit clarity.
        if ($user->can(Permission::CompartmentOpen->value, $compartment)) {
            $aggregate->authorize(
                commandId: $commandId,
                actorUserId: $user->id,
                compartmentUuid: (string) $compartment->id,
                authorizationType: 'manager_override'
            )->persist();

            return [
                'authorized' => true,
                'command_id' => $commandId,
                'reason' => null,
            ];
        }

        // Check direct access first so its authorizationType takes precedence.
        if ($this->hasActiveDirectAccess($user, $compartment)) {
            $aggregate->authorize(
                commandId: $commandId,
                actorUserId: $user->id,
                compartmentUuid: (string) $compartment->id,
                authorizationType: 'granted_access'
            )->persist();

            return [
                'authorized' => true,
                'command_id' => $commandId,
                'reason' => null,
            ];
        }

        if ($this->hasActiveGroupAccess($user, $compartment)) {
            $aggregate->authorize(
                commandId: $commandId,
                actorUserId: $user->id,
                compartmentUuid: (string) $compartment->id,
                authorizationType: 'group_access'
            )->persist();

            return [
                'authorized' => true,
                'command_id' => $commandId,
                'reason' => null,
            ];
        }

        $aggregate->deny(
            commandId: $commandId,
            actorUserId: $user->id,
            compartmentUuid: (string) $compartment->id,
            reason: 'missing_active_access'
        )->persist();

        return [
            'authorized' => false,
            'command_id' => $commandId,
            'reason' => 'missing_active_access',
        ];
    }

    /**
     * @param  bool  $isGrant  A grant adds access. A revoke reduces it, so an
     *                         organization admin may revoke that of an admin.
     *
     * @throws AuthorizationException
     */
    private function ensureCanManageAccess(User $actor, User $target, Compartment $compartment, bool $isGrant = false): void
    {
        throw_unless(
            // ADR-0067 decision 11: the permission of the organization of the compartment.
            $actor->can(Permission::CompartmentAccessManage->value, $compartment),
            AuthorizationException::class,
            'You are not allowed to grant or revoke compartment access.'
        );

        throw_unless(
            $actor->mayActOnAdminAccountOf($target, reducesAccessIn: $isGrant ? null : $compartment->organization_id),
            AuthorizationException::class,
            'You are not allowed to grant or revoke compartment access for admin users.'
        );
    }

    /**
     * @throws AuthorizationException
     */
    private function requireActor(?User $actor): User
    {
        $actor ??= Auth::user();

        throw_unless(
            $actor instanceof User,
            AuthorizationException::class,
            'You are not allowed to grant or revoke compartment access.'
        );

        return $actor;
    }
}
