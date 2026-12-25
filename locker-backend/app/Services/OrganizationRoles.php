<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OrganizationRole;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The one reader of roles (ADR-0067 decision 12): the installation roles
 * (user_roles) and the role of each membership (organization_user). It never
 * reads the organization context, so a caller must name the organization, and
 * a queued job gets the same answer as a panel request. RoleReadBoundaryTest
 * fails when other code reads a role.
 */
class OrganizationRoles
{
    /**
     * The people of an organization who hold the permission: through their
     * role in this organization, or through an installation role when they are
     * members of it. Use this for data that must stay in the organization.
     *
     * @return list<int>
     */
    public function userIdsWithPermissionIn(int $organizationId, Permission $permission): array
    {
        $organizationRoles = array_filter(
            OrganizationRole::cases(),
            static fn (OrganizationRole $role): bool => in_array($permission, $role->permissions(), true),
        );

        return $this->toIds(DB::table('organization_user')
            ->where('organization_id', $organizationId)
            ->where(fn (QueryBuilder $query) => $query
                ->whereIn('role', array_map(static fn (OrganizationRole $role): string => $role->value, $organizationRoles))
                ->orWhereIn('user_id', $this->installationHoldersOf($permission)->select('user_id')))
            ->pluck('user_id')
            ->all());
    }

    /**
     * Everyone whose installation role holds the permission, in any
     * organization or in none.
     *
     * @return list<int>
     */
    public function userIdsWithInstallationPermission(Permission $permission): array
    {
        return $this->toIds($this->installationHoldersOf($permission)->pluck('user_id')->all());
    }

    /**
     * Uses the loaded `userRoles` relation, because panel tables check each row.
     *
     * @return list<string>
     */
    public function installationRoleNamesOf(User $user): array
    {
        $roles = $user->relationLoaded('userRoles')
            ? $user->userRoles->pluck('role')
            : UserRole::query()->where('user_id', $user->getKey())->pluck('role');

        return array_values(array_map(static fn (mixed $role): string => (string) $role, $roles->all()));
    }

    /**
     * The role of each membership, by organization id. Uses the loaded
     * `organizations` relation, because panel tables check each row.
     *
     * @return array<int, string>
     */
    public function membershipRolesOf(User $user): array
    {
        if ($user->relationLoaded('organizations')) {
            return $user->organizations
                ->mapWithKeys(static fn (Organization $organization): array => [(int) $organization->getKey() => (string) $organization->getRelationValue('pivot')?->getAttribute('role')])
                ->all();
        }

        return DB::table('organization_user')
            ->where('user_id', $user->getKey())
            ->pluck('role', 'organization_id')
            ->mapWithKeys(static fn (mixed $role, mixed $organizationId): array => [(int) $organizationId => (string) $role])
            ->all();
    }

    /**
     * The user ids that hold one of these installation roles, as a subquery.
     *
     * @return Builder<UserRole>
     */
    public function installationRoleHolders(Role ...$roles): Builder
    {
        return UserRole::query()
            ->whereIn('role', array_map(static fn (Role $role): string => $role->value, $roles))
            ->select('user_id');
    }

    /**
     * The user ids that are admin of any organization, as a subquery.
     */
    public function organizationAdmins(): QueryBuilder
    {
        return DB::table('organization_user')
            ->where('role', OrganizationRole::Admin->value)
            ->select('user_id');
    }

    /**
     * The organizations whose only admins are these users.
     *
     * @param  array<int, int>  $userIds
     * @return list<int>
     */
    public function organizationIdsAdministeredOnlyBy(array $userIds): array
    {
        $otherAdmins = DB::table('organization_user')
            ->where('role', OrganizationRole::Admin->value)
            ->whereNotIn('user_id', $userIds)
            ->select('organization_id');

        return $this->toIds(DB::table('organization_user')
            ->where('role', OrganizationRole::Admin->value)
            ->whereIn('user_id', $userIds)
            ->whereNotIn('organization_id', $otherAdmins)
            ->pluck('organization_id')
            ->all());
    }

    public function installationAdminCount(): int
    {
        return $this->installationRoleHolders(Role::PlatformAdmin)->count();
    }

    public function hasOtherInstallationAdmin(int $excludedUserId): bool
    {
        return $this->installationRoleHolders(Role::PlatformAdmin)
            ->where('user_id', '!=', $excludedUserId)
            ->exists();
    }

    /**
     * The holders of the deprecated global admin role who are not platform
     * admins, so they still wait for the upgrade. The role gives no rights.
     *
     * @deprecated Remove it together with {@see Role::LEGACY_ADMIN}.
     *
     * @return list<int>
     */
    public function deprecatedAdminIds(): array
    {
        return $this->toIds(UserRole::query()
            ->where('role', Role::LEGACY_ADMIN)
            ->whereNotIn('user_id', $this->installationRoleHolders(Role::PlatformAdmin))
            ->orderBy('user_id')
            ->pluck('user_id')
            ->all());
    }

    /**
     * The holders of the deprecated global manager role who are not manager or
     * admin of the default organization, so they still wait for the upgrade.
     * The role gives no rights. A user who loses the manager role of the
     * default organization also loses the deprecated row, so this never finds
     * a demoted manager.
     *
     * @deprecated Remove it together with {@see Role::LEGACY_MANAGER}.
     *
     * @return list<int>
     */
    public function deprecatedManagerIds(): array
    {
        return $this->toIds(UserRole::query()
            ->where('role', Role::LEGACY_MANAGER)
            ->whereNotIn('user_id', DB::table('organization_user')
                ->whereIn('organization_id', Organization::query()->where('slug', Organization::DEFAULT_SLUG)->select('id'))
                ->whereIn('role', [OrganizationRole::Manager->value, OrganizationRole::Admin->value])
                ->select('user_id'))
            ->orderBy('user_id')
            ->pluck('user_id')
            ->all());
    }

    /**
     * Row locks for LastAdminGuard; held until the transaction ends.
     */
    public function lockInstallationAdmins(): void
    {
        $this->installationRoleHolders(Role::PlatformAdmin)->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * @return Builder<UserRole>
     */
    private function installationHoldersOf(Permission $permission): Builder
    {
        return UserRole::query()->whereIn('role', Role::valuesWithPermission($permission));
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @return list<int>
     */
    private function toIds(array $ids): array
    {
        return array_values(array_unique(array_map('intval', $ids)));
    }
}
