<?php

declare(strict_types=1);

namespace App\Services;

use App\Aggregates\UserRoleAggregate;
use App\Enums\Permission;
use App\Enums\Role;
use App\Exceptions\LastAdminException;
use App\Exceptions\MissingOrganizationContextException;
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
     * Grant the admin role without the last-admin guard or an authorization
     * check; used for bootstrapping (first admin, seeding).
     */
    public function grantAdmin(User $target, ?int $actorUserId = null): void
    {
        UserRoleAggregate::retrieve(UserRoleAggregate::aggregateUuidFor($target->id))
            ->grantRole($target->id, Role::Admin->value, $actorUserId, now())
            ->persist();

        $target->flushPermissionCache();
    }

    /**
     * Revoke the admin role without the last-admin guard or an authorization
     * check. Use changeRole() for anything a person triggers.
     */
    public function revokeAdmin(User $target, ?int $actorUserId = null): void
    {
        UserRoleAggregate::retrieve(UserRoleAggregate::aggregateUuidFor($target->id))
            ->revokeRole($target->id, Role::Admin->value, $actorUserId, now())
            ->persist();

        $target->flushPermissionCache();
    }

    /**
     * Set the target's single role. Role::User means "no stored role binding"
     * and clears all bindings. Extra roles a user may still hold from the old
     * multi-role UI are revoked, normalizing the user to one role.
     *
     * Returns false when the change would demote the last admin.
     *
     * @throws AuthorizationException
     */
    public function changeRole(User $actor, User $target, Role $role): bool
    {
        $this->ensureCanManageRoles($actor);

        $selected = $role === Role::User ? [] : [$role->value];

        $changed = $this->lastAdminGuard->attempt(function () use ($actor, $target, $selected): void {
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

            foreach (array_diff($current, $selected) as $roleName) {
                UserRoleAggregate::retrieve(UserRoleAggregate::aggregateUuidFor($target->id))
                    ->revokeRole($target->id, $roleName, $actor->id, now())
                    ->persist();
            }
        });

        // Drop the memoized roles either way: on success they changed, and on a
        // rollback the pre-mutation read above must not be trusted.
        $target->flushPermissionCache();
        $target->unsetRelation('userRoles');

        return $changed;
    }

    /**
     * Whether the actor may delete the account. An organization admin deletes
     * the own account only when each organization of the admin keeps another
     * admin (ADR-0067 decision 13).
     */
    public function canDeleteAccount(User $actor, User $target): bool
    {
        return $this->canManageAccount($actor, $target)
            && ! $this->isSelfDeletionOfLastOrganizationAdmin($actor, $target);
    }

    private function isSelfDeletionOfLastOrganizationAdmin(User $actor, User $target): bool
    {
        // Only an installation admin holds the rights of every organization
        // admin, so only an installation admin skips decision 13.
        return $actor->is($target)
            && ! $actor->isAdmin()
            && $target->isLastAdminOfAnOrganization();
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
            throw_unless(
                $this->canDeleteAccount($actor, $target),
                AuthorizationException::class,
                'You are not allowed to delete this account.'
            );
        }

        return $this->lastAdminGuard->attempt(function () use ($actor, $targets): void {
            foreach ($targets as $target) {
                // Check again under the lock: two admins of one organization
                // may delete their own accounts at the same time.
                throw_if($this->isSelfDeletionOfLastOrganizationAdmin($actor, $target), LastAdminException::class);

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
