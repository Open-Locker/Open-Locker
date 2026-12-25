<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The installation roles (ADR-0067 decisions 9 and 10). They are valid in
 * every organization; {@see OrganizationRole} holds the roles inside one.
 */
enum Role: string
{
    case User = 'user';
    case PlatformAdmin = 'platform_admin';

    /**
     * The global admin role from before #485. It is not a case, so it gives no
     * rights. A stored row stays only for a rollback to the version before
     * `platform_admin`. New code must not grant it or give rights for it.
     * In the app, only two places may name it (RoleReadBoundaryTest):
     * UserAdministrationService::changeRole() removes it, and
     * OrganizationRoles::deprecatedAdminIds() finds the admins that still wait
     * for the upgrade. Old stored events with this value stay readable.
     *
     * @deprecated Replaced by {@see self::PlatformAdmin}. Remove it in a later
     *             release, when a rollback to a version before
     *             `platform_admin` is no longer supported. Remove the
     *             `platform-admins:upgrade` command and the guard in
     *             `first-admin:create` with it.
     */
    public const LEGACY_ADMIN = 'admin';

    /**
     * The global manager role from before #491. It is not a case, so it gives
     * no rights: {@see OrganizationRole::Manager} replaces it. A stored row
     * stays only for a rollback, as with {@see self::LEGACY_ADMIN}, and the
     * same two classes may name it (RoleReadBoundaryTest). Old stored events
     * with this value stay readable.
     *
     * @deprecated Remove it together with {@see self::LEGACY_ADMIN}.
     */
    public const LEGACY_MANAGER = 'manager';

    public function label(): string
    {
        return match ($this) {
            self::User => __('User'),
            self::PlatformAdmin => __('Platform administrator'),
        };
    }

    /**
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::User => [],
            self::PlatformAdmin => Permission::cases(),
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $role): string => $role->value, self::cases());
    }

    /**
     * @return list<string>
     */
    public static function valuesWithPermission(Permission $permission): array
    {
        return array_values(array_map(
            static fn (self $role): string => $role->value,
            array_filter(
                self::cases(),
                static fn (self $role): bool => in_array($permission, $role->permissions(), true),
            ),
        ));
    }
}
