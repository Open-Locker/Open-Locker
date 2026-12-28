<?php

declare(strict_types=1);

namespace App\Services;

use App\Aggregates\UserRoleAggregate;
use App\Enums\OrganizationRole;
use App\Enums\Permission;
use App\Enums\Role;
use App\Exceptions\LastAdminException;
use App\Exceptions\MissingOrganizationContextException;
use App\Exceptions\OrganizationMismatchException;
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
        private readonly CompartmentAccessService $compartmentAccess,
        private readonly GroupAccessService $groupAccess,
        private readonly AuthService $authService,
        private readonly AuthorizedChange $authorizedChange,
    ) {}

    /**
     * Create a user in the context organization. If the email already has an
     * account, that account joins the organization and its profile stays
     * unchanged (ADR-0067 decision 20). An account that joins gets a notice;
     * `wasRecentlyCreated` tells the caller that the account is new.
     *
     * @param  array{email: string, first_name: string, last_name: string, password: string}  $attributes
     * @param  User|null  $actor  The person who creates the user. Null only for
     *                            bootstrapping (first admin), without a rights check.
     *
     * @throws AuthorizationException
     * @throws MissingOrganizationContextException
     */
    public function createMember(array $attributes, ?User $actor = null): User
    {
        $organization = $this->organizationContext->require();

        $email = Str::lower($attributes['email']);

        $create = function () use ($email, $attributes, $organization, $actor): array {
            // The lock makes this wait for an email change of the account at
            // the same moment, and then look for the address again.
            $user = User::query()->lock('for no key update')->firstOrCreate(['email' => $email], $attributes);
            $joined = ! $user->wasRecentlyCreated && ! $user->isMemberOfOrganization($organization->id);

            $this->memberships->addMember($organization, $user, $actor?->id);

            return [$user, $joined];
        };

        [$user, $joined] = $actor === null
            ? DB::transaction($create)
            : $this->authorizedChange->run(
                $actor,
                User::query()->where('email', $email)->get(),
                authorize: fn () => $this->ensureCanCreateMember($actor, $organization),
                change: $create,
            );

        if ($joined) {
            $user->notify(new AddedToOrganizationNotification($organization->name));
        }

        return $user;
    }

    /**
     * The same rule as UserResource::canCreate().
     *
     * @throws AuthorizationException
     */
    private function ensureCanCreateMember(User $actor, Organization $organization): void
    {
        throw_unless(
            $actor->can(Permission::UsersManage->value, $organization),
            AuthorizationException::class,
            'You are not allowed to create users.'
        );
    }

    public function canManageUser(User $actor, User $target): bool
    {
        if (! $actor->can(Permission::UsersManage->value)) {
            return false;
        }

        if ($actor->can(Permission::RolesManage->value)) {
            return true;
        }

        return $actor->mayActOnAdminAccountOf($target);
    }

    /**
     * Whether the actor may act on the account itself: the password, the email
     * verification and the deletion. These reach every organization of the
     * user. A platform admin holds this right everywhere. An organization
     * admin or manager holds it only with such a role in each organization of
     * the user, and never for an admin (ADR-0067 decision 20).
     * canChangeProfile() adds a rule for the name and the email.
     */
    public function canManageAccount(User $actor, User $target): bool
    {
        if (! $this->canManageUser($actor, $target)) {
            return false;
        }

        if ($actor->can(Permission::RolesManage->value)) {
            return true;
        }

        $organizationIds = $target->organizationIds();

        return $organizationIds !== []
            && array_diff($organizationIds, $actor->organizationIdsWithPermission(Permission::UsersManage)) === [];
    }

    /**
     * Whether the actor may change the name and the email of the account. For
     * a manager, only the manager, a platform admin, or an admin of each
     * organization where the target is a manager may do it: the email is the
     * way into the account, and two managers have the same rights (ADR-0067,
     * note of 2026-12-25).
     */
    public function canChangeProfile(User $actor, User $target): bool
    {
        if (! $this->canManageAccount($actor, $target)) {
            return false;
        }

        if ($actor->is($target) || $actor->can(Permission::RolesManage->value)) {
            return true;
        }

        $managedIds = array_filter($target->organizationIds(), $target->isManagerOfOrganization(...));

        return array_diff($managedIds, $actor->administeredOrganizationIds()) === [];
    }

    /**
     * Change the name and the email of an account. The rights are checked
     * under the lock: the target may have become an admin or a manager since
     * the page opened.
     *
     * @throws AuthorizationException
     */
    public function updateProfile(User $actor, User $target, string $firstName, string $lastName, string $email): User
    {
        return $this->authorizedChange->run(
            $actor,
            [$target],
            authorize: function () use ($actor, $target): void {
                throw_unless(
                    $this->canChangeProfile($actor, $target),
                    AuthorizationException::class,
                    'You are not allowed to change this account.'
                );
            },
            change: fn (): User => $this->authService->updateProfile($target, $firstName, $lastName, $email),
        );
    }

    /**
     * Whether the actor deletes accounts at all. A deletion reaches every
     * organization, so only a platform admin holds this right. For an
     * organization role, removeMembers() takes the place of a deletion. With
     * one organization there is no removal, so its managers and admins delete
     * accounts (ADR-0067 decision 20).
     */
    public function canDeleteAccounts(User $actor): bool
    {
        return $actor->can(Permission::RolesManage->value)
            || (! config('organizations.multi_organization')
                && $actor->hasPermissionIn($this->organizationContext->require()->id, Permission::UsersManage));
    }

    public function canDeleteAccount(User $actor, User $target): bool
    {
        return $this->canDeleteAccounts($actor) && $this->canManageAccount($actor, $target);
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
     * follows: a platform admin is its admin, everyone else gets the given
     * role. So a demotion takes all admin rights, as before organizations.
     * With the mode on, the organization roles stay (ADR-0067 decision 13).
     *
     * Returns false when the change would demote the last platform admin.
     *
     * @param  OrganizationRole  $roleInDefault  The role in the default organization of a user who
     *                                           is not a platform admin. Only for mode off.
     *
     * @throws AuthorizationException
     * @throws OrganizationMismatchException when the target shall become a manager but is not a member
     */
    public function changeRole(User $actor, User $target, Role $role, OrganizationRole $roleInDefault = OrganizationRole::Member): bool
    {
        $selected = $role === Role::User ? [] : [$role->value];

        if ($role === Role::PlatformAdmin) {
            $roleInDefault = OrganizationRole::Admin;
        }

        $change = function () use ($actor, $target, $role, $selected, $roleInDefault): void {
            // A deleted user has no roles to change. The projector skips such a
            // user, so without this check the change would look successful.
            User::query()->whereKey($target->id)->firstOrFail();

            // Someone who is no member gets no role there, so refuse before
            // this change takes another role away.
            $default = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
            throw_if(
                ! config('organizations.multi_organization')
                    && $roleInDefault === OrganizationRole::Manager
                    && ! $target->isMemberOfOrganization($default->id),
                OrganizationMismatchException::userNotMemberOfOrganization(),
            );

            $current = $target->roleNames();

            foreach (array_diff($selected, $current) as $roleName) {
                UserRoleAggregate::retrieve(UserRoleAggregate::aggregateUuidFor($target->id))
                    ->grantRole($target->id, $roleName, $actor->id, now())
                    ->persist();
            }

            // The deprecated row goes away together with the platform admin role.
            $kept = $role === Role::PlatformAdmin ? [...$selected, Role::LEGACY_ADMIN] : $selected;

            // The deprecated manager row follows the role in the default organization.
            if (config('organizations.multi_organization') || $roleInDefault === OrganizationRole::Manager) {
                $kept[] = Role::LEGACY_MANAGER;
            }

            foreach (array_diff($current, $kept) as $roleName) {
                UserRoleAggregate::retrieve(UserRoleAggregate::aggregateUuidFor($target->id))
                    ->revokeRole($target->id, $roleName, $actor->id, now())
                    ->persist();
            }

            if (! config('organizations.multi_organization')) {
                $this->memberships->changeRole(
                    organization: $default,
                    user: $target,
                    role: $roleInDefault,
                    actorUserId: $actor->id,
                );
            }
        };

        $changed = $this->lastAdminGuard->attempt(fn () => $this->authorizedChange->run(
            $actor,
            [$target],
            authorize: fn () => $this->ensureCanManageRoles($actor),
            change: $change,
        ));

        // Drop the memoized roles either way: on success they changed, and on a
        // rollback the pre-mutation read above must not be trusted.
        $target->flushPermissionCache();
        $target->unsetRelation('userRoles');

        return $changed;
    }

    /**
     * The names of the organizations that lose their last admin when these
     * users are deleted, or when they leave the given organization or lose
     * its admin role (ADR-0067 decision 13). The change stays allowed; the
     * panel shows the names as a warning.
     *
     * @param  iterable<int, User>  $users
     * @param  Organization|null  $only  The organization that changes; null for
     *                                   a deletion, which reaches all of them.
     * @return list<string>
     */
    public function organizationsLeftWithoutAdmin(iterable $users, ?Organization $only = null): array
    {
        $userIds = collect($users)->map(fn (User $user): int => $user->id)->all();

        if ($userIds === []) {
            return [];
        }

        $organizationIds = $this->organizationRoles->organizationIdsAdministeredOnlyBy($userIds);

        return $this->namesOf($only === null ? $organizationIds : array_intersect($organizationIds, [$only->id]));
    }

    /**
     * The names of the organizations where nobody gets the help requests and
     * the locker alerts any more when these users are deleted, or when they
     * leave the given organization (ADR-0067 decision 12). The change stays
     * allowed; the panel shows the names as a warning.
     *
     * @param  iterable<int, User>  $users
     * @param  Organization|null  $only  The organization that changes; null for
     *                                   a deletion, which reaches all of them.
     * @return list<string>
     */
    public function organizationsLeftWithoutAlertRecipient(iterable $users, ?Organization $only = null): array
    {
        $users = collect($users);
        $userIds = $users->map(fn (User $user): int => $user->id)->all();
        $organizationIds = $only === null
            ? $users->flatMap(fn (User $user): array => $user->organizationIds())->unique()->all()
            : [$only->id];

        return $this->namesOf(array_filter($organizationIds, fn (int $id): bool => $this->areOnlyAlertRecipients($userIds, $id)));
    }

    /**
     * The same for a role change with changeRole(). A role in an organization
     * stays, except the one in the default organization while
     * multi-organization mode is off.
     *
     * @return list<string>
     */
    public function organizationsLeftWithoutAlertRecipientByRole(User $target, Role $role, OrganizationRole $roleInDefault = OrganizationRole::Member): array
    {
        // A platform admin gets the alerts of each organization they are a member of.
        if ($role === Role::PlatformAdmin) {
            return [];
        }

        $changedId = config('organizations.multi_organization')
            ? null
            : Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail()->id;

        return $this->namesOf(array_filter($target->organizationIds(), function (int $id) use ($target, $roleInDefault, $changedId): bool {
            $keepsAlerts = $id === $changedId
                ? in_array(Permission::CompartmentOpen, $roleInDefault->permissions(), true)
                : $target->hasPermissionIn($id, Permission::CompartmentOpen);

            return ! $keepsAlerts && $this->areOnlyAlertRecipients([$target->id], $id);
        }));
    }

    /**
     * @param  array<int, int>  $userIds
     */
    private function areOnlyAlertRecipients(array $userIds, int $organizationId): bool
    {
        $recipientIds = $this->organizationRoles->userIdsWithPermissionIn($organizationId, Permission::CompartmentOpen);

        return $recipientIds !== [] && array_diff($recipientIds, $userIds) === [];
    }

    /**
     * @param  array<int, int>  $organizationIds
     * @return list<string>
     */
    private function namesOf(array $organizationIds): array
    {
        return array_values(Organization::query()
            ->whereIn('id', $organizationIds)
            ->orderBy('name')
            ->get(['name'])
            ->map(fn (Organization $organization): string => $organization->name)
            ->all());
    }

    /**
     * Whether nobody gets the help requests and the locker alerts of the
     * organization any more when this user loses the manager role there
     * (ADR-0067 decision 12). A platform admin who is a member still gets them.
     */
    public function isLastAlertRecipient(User $user, Organization $organization): bool
    {
        return ! $user->isPlatformAdmin()
            && $this->areOnlyAlertRecipients([$user->id], $organization->id);
    }

    /**
     * Whether the actor may give and take the organization roles. The
     * only place of this rule: only a platform admin holds roles.manage
     * (ADR-0067 decision 9).
     */
    public function canManageOrganizationRoles(User $actor, Organization $organization): bool
    {
        return $actor->can(Permission::RolesManage->value, $organization);
    }

    /**
     * Give or take the admin or manager role of one organization.
     *
     * @throws AuthorizationException
     * @throws OrganizationMismatchException when the target is not a member
     */
    public function changeOrganizationRole(User $actor, User $target, Organization $organization, OrganizationRole $role): void
    {
        $this->authorizedChange->run(
            $actor,
            [$target],
            authorize: function () use ($actor, $organization): void {
                throw_unless(
                    $this->canManageOrganizationRoles($actor, $organization),
                    AuthorizationException::class,
                    'You are not allowed to change the organization role.'
                );
            },
            change: function () use ($actor, $target, $organization, $role): void {
                throw_unless($target->isMemberOfOrganization($organization->id), OrganizationMismatchException::userNotMemberOfOrganization());

                $this->memberships->changeRole($organization, $target, $role, $actor->id);

                if ($role !== OrganizationRole::Manager) {
                    $this->revokeDeprecatedManagerRole($organization, $target, $actor);
                }
            },
        );
    }

    /**
     * Whether the actor may remove the target from the organization (ADR-0067
     * decision 20). An organization admin does not remove another admin of
     * the same organization or themselves, because the removal also takes the
     * admin role. For the same reason, a manager does not remove another
     * manager or themselves, and also no admin (ADR-0022).
     */
    public function canRemoveMember(User $actor, User $target, Organization $organization): bool
    {
        if ($this->canManageOrganizationRoles($actor, $organization)) {
            return true;
        }

        return $actor->hasPermissionIn($organization->id, Permission::UsersManage)
            && ! $target->isAdminOfOrganization($organization->id)
            && ! ($actor->isManagerOfOrganization($organization->id) && $target->isManagerOfOrganization($organization->id))
            && $actor->mayActOnAdminAccountOf($target, reducesAccessIn: $organization->id);
    }

    /**
     * Remove members from one organization, all of them or none. The accounts
     * and the other organizations stay. The removal revokes the direct grants
     * and the group memberships of this organization first (ADR-0067
     * decision 4). It ignores a user who is not a member.
     *
     * @param  iterable<int, User>  $targets
     *
     * @throws AuthorizationException
     */
    public function removeMembers(User $actor, Organization $organization, iterable $targets): void
    {
        $targets = collect($targets);

        $this->authorizedChange->run(
            $actor,
            $targets,
            authorize: function () use ($actor, $organization, $targets): void {
                foreach ($targets as $target) {
                    throw_unless(
                        $this->canRemoveMember($actor, $target, $organization),
                        AuthorizationException::class,
                        'You are not allowed to remove this user from the organization.'
                    );
                }
            },
            change: function () use ($actor, $organization, $targets): void {
                foreach ($targets as $target) {
                    if (! $target->isMemberOfOrganization($organization->id)) {
                        continue;
                    }

                    $this->compartmentAccess->revokeAllIn($organization, $target, $actor);
                    $this->groupAccess->removeFromAllIn($organization, $target, $actor);
                    $this->memberships->removeMember($organization, $target, $actor->id);
                    $this->revokeDeprecatedManagerRole($organization, $target, $actor);
                }
            },
        );
    }

    /**
     * The deprecated global manager row stands for the manager role of the
     * default organization. Without this, a rollback or a later upgrade gives
     * the role back to a user who lost it.
     */
    private function revokeDeprecatedManagerRole(Organization $organization, User $target, User $actor): void
    {
        if ($organization->slug !== Organization::DEFAULT_SLUG) {
            return;
        }

        // Records nothing when the user does not hold it.
        UserRoleAggregate::retrieve(UserRoleAggregate::aggregateUuidFor($target->id))
            ->revokeRole($target->id, Role::LEGACY_MANAGER, $actor->id, now())
            ->persist();
        $target->flushPermissionCache();
        $target->unsetRelation('userRoles');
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

        return $this->lastAdminGuard->attempt(fn () => $this->authorizedChange->run(
            $actor,
            $targets,
            authorize: function () use ($actor, $targets): void {
                foreach ($targets as $target) {
                    throw_unless(
                        $this->canDeleteAccount($actor, $target),
                        AuthorizationException::class,
                        'You are not allowed to delete this account.'
                    );
                }
            },
            change: function () use ($targets): void {
                foreach ($targets as $target) {
                    // The model's deleting hook vetoes by returning false rather
                    // than throwing, which would otherwise commit as a silent no-op.
                    throw_unless($target->delete(), LastAdminException::class);
                }
            },
        ));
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
