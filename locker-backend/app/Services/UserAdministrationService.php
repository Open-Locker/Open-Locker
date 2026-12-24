<?php

declare(strict_types=1);

namespace App\Services;

use App\Aggregates\UserRoleAggregate;
use App\Enums\OrganizationRole;
use App\Enums\Permission;
use App\Enums\Role;
use App\Exceptions\LastAdminException;
use App\Exceptions\MissingOrganizationContextException;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\Organizations\AddedToOrganizationNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class UserAdministrationService
{
    public function __construct(
        private readonly LastAdminGuard $lastAdminGuard,
        private readonly OrganizationContext $organizationContext,
        private readonly OrganizationMembershipService $memberships,
        private readonly OrganizationRoles $organizationRoles,
    ) {}

    /**
     * Create a user in the context organization. If the email already has an
     * account, that account joins the organization and its profile stays
     * unchanged (ADR-0067 decision 20). An account that joins gets a notice;
     * `wasRecentlyCreated` tells the caller that the account is new.
     *
     * @param  array{email: string, first_name: string, last_name: string, password: string}  $attributes
     *
     * @throws MissingOrganizationContextException
     */
    public function createMember(array $attributes, ?int $actorUserId = null): User
    {
        $organization = $this->organizationContext->require();

        [$user, $joined] = DB::transaction(function () use ($attributes, $organization, $actorUserId): array {
            $user = User::query()->firstOrCreate(['email' => Str::lower($attributes['email'])], $attributes);
            $joined = ! $user->wasRecentlyCreated && ! $user->isMemberOfOrganization($organization->id);

            $this->memberships->addMember($organization, $user, $actorUserId);

            return [$user, $joined];
        });

        if ($joined) {
            $user->notify(new AddedToOrganizationNotification($organization->name));
        }

        return $user;
    }

    public function canManageUser(User $actor, User $target): bool
    {
        if (! $actor->can(Permission::UsersManage->value)) {
            return false;
        }

        if ($actor->can(Permission::RolesManage->value)) {
            return true;
        }

        if (! $actor->mayActOnAdminAccountOf($target)) {
            return false;
        }

        // An organization admin holds users.manage only through the
        // organization role. An installation role holds rights in every
        // organization, so such an account stays with the installation roles.
        return $actor->mayActOnInstallationRolesOf($target);
    }

    /**
     * Whether the actor may change the account itself: the profile, the
     * password, the email verification and the deletion. These reach every
     * organization of the user. An installation role holds this right
     * everywhere. An organization admin holds it only when they administer
     * each organization of the user, and never for a user with an
     * installation role (ADR-0067 decision 20).
     */
    public function canManageAccount(User $actor, User $target): bool
    {
        if (! $this->canManageUser($actor, $target)) {
            return false;
        }

        if ($actor->hasPermission(Permission::UsersManage)) {
            return true;
        }

        $organizationIds = $target->organizationIds();

        return $organizationIds !== []
            && array_diff($organizationIds, $actor->administeredOrganizationIds()) === [];
    }

    /**
     * Grant the platform admin role without the last-admin guard or an authorization
     * check; used for bootstrapping (first admin, seeding).
     */
    public function grantAdmin(User $target, ?int $actorUserId = null): void
    {
        UserRoleAggregate::retrieve(UserRoleAggregate::aggregateUuidFor($target->id))
            ->grantRole($target->id, Role::PlatformAdmin->value, $actorUserId, now())
            ->persist();

        $target->flushPermissionCache();
    }

    /**
     * Set the target's single role. Role::User means "no stored role binding"
     * and clears all bindings. Extra roles a user may still hold from the old
     * multi-role UI are revoked, normalizing the user to one role.
     *
     * With multi-organization mode off, the role in the default organization
     * follows: a platform admin is its admin, everyone else a member. So a
     * demotion takes all admin rights, as before organizations. With the mode
     * on, the organization roles stay (ADR-0067 decision 13).
     *
     * Returns false when the change would demote the last platform admin.
     *
     * @throws AuthorizationException
     */
    public function changeRole(User $actor, User $target, Role $role): bool
    {
        $this->ensureCanManageRoles($actor);

        $selected = $role === Role::User ? [] : [$role->value];

        $changed = $this->lastAdminGuard->attempt(function () use ($actor, $target, $role, $selected): void {
            // A deleted user has no roles to change. The projector skips such a
            // user, so without this check the change would look successful.
            User::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();

            // Read the current roles inside the guarded transaction: a concurrent
            // request may have changed them since the form was rendered.
            $target->flushPermissionCache();
            $target->unsetRelation('userRoles');
            $current = $target->roleNames();

            foreach (array_diff($selected, $current) as $roleName) {
                UserRoleAggregate::retrieve(UserRoleAggregate::aggregateUuidFor($target->id))
                    ->grantRole($target->id, $roleName, $actor->id, now())
                    ->persist();
            }

            // The deprecated row goes away together with the platform admin role.
            $kept = $role === Role::PlatformAdmin ? [...$selected, Role::LEGACY_ADMIN] : $selected;

            foreach (array_diff($current, $kept) as $roleName) {
                UserRoleAggregate::retrieve(UserRoleAggregate::aggregateUuidFor($target->id))
                    ->revokeRole($target->id, $roleName, $actor->id, now())
                    ->persist();
            }

            if (! config('organizations.multi_organization')) {
                $this->memberships->changeRole(
                    organization: Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail(),
                    user: $target,
                    role: $role === Role::PlatformAdmin ? OrganizationRole::Admin : OrganizationRole::Member,
                    actorUserId: $actor->id,
                );
            }
        });

        // Drop the memoized roles either way: on success they changed, and on a
        // rollback the pre-mutation read above must not be trusted.
        $target->flushPermissionCache();
        $target->unsetRelation('userRoles');

        return $changed;
    }

    /**
     * The names of the organizations that lose their last admin when these
     * users are deleted (ADR-0067 decision 13). The deletion stays allowed;
     * the panel shows the names as a warning.
     *
     * @param  iterable<int, User>  $users
     * @return list<string>
     */
    public function organizationsLeftWithoutAdmin(iterable $users): array
    {
        $userIds = collect($users)->map(fn (User $user): int => $user->id)->all();

        if ($userIds === []) {
            return [];
        }

        return array_values(Organization::query()
            ->whereIn('id', $this->organizationRoles->organizationIdsAdministeredOnlyBy($userIds))
            ->orderBy('name')
            ->get(['name'])
            ->map(fn (Organization $organization): string => $organization->name)
            ->all());
    }

    /**
     * Delete the target user.
     *
     * Returns false when the deletion would leave no administrator.
     *
     * @throws AuthorizationException
     */
    public function deleteUser(User $actor, User $target): bool
    {
        return $this->deleteUsers($actor, [$target]);
    }

    /**
     * Delete several users as one all-or-nothing operation, so a selection can
     * never be split into "some deleted, no admin left".
     *
     * @param  iterable<int, User>  $targets
     *
     * @throws AuthorizationException
     */
    public function deleteUsers(User $actor, iterable $targets): bool
    {
        $targets = collect($targets);

        foreach ($targets as $target) {
            $this->ensureCanManageAccount($actor, $target);
        }

        return $this->lastAdminGuard->attempt(function () use ($targets): void {
            foreach ($targets as $target) {
                // The model's deleting hook vetoes by returning false rather
                // than throwing, which would otherwise commit as a silent no-op.
                throw_unless($target->delete(), LastAdminException::class);
            }
        });
    }

    /**
     * @throws AuthorizationException
     */
    public function sendPasswordResetLink(User $actor, User $target): string
    {
        $this->ensureCanManageAccount($actor, $target);

        return $target->sendAdminPasswordResetLink();
    }

    /**
     * @throws AuthorizationException
     */
    public function sendVerificationEmail(User $actor, User $target): bool
    {
        $this->ensureCanManageAccount($actor, $target);

        return $target->sendAdminVerificationEmail();
    }

    /**
     * @throws AuthorizationException
     */
    public function ensureCanManageAccount(User $actor, User $target): void
    {
        throw_unless(
            $this->canManageAccount($actor, $target),
            AuthorizationException::class,
            'You are not allowed to change this account.'
        );
    }

    /**
     * @throws AuthorizationException
     */
    public function ensureCanManageRoles(User $actor): void
    {
        throw_unless(
            $actor->can(Permission::RolesManage->value),
            AuthorizationException::class,
            'You are not allowed to manage roles.'
        );
    }
}
