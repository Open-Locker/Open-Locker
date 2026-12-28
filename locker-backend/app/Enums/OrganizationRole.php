<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * A user's role inside one organization (ADR-0067 decision 9), stored on the
 * membership. Independent of the installation-wide roles in {@see Role}.
 */
enum OrganizationRole: string
{
    case Member = 'member';
    case Manager = 'manager';
    case Admin = 'admin';

    /**
     * Permissions this role holds inside its own organization. An admin holds
     * every organization-scoped permission (ADR-0067 decision 10). A manager
     * works with people, groups, access and compartments (#491).
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Member => [],
            self::Manager => [
                Permission::PanelAccess,
                Permission::UsersManage,
                Permission::GroupsManage,
                Permission::CompartmentAccessManage,
                Permission::CompartmentOpen,
            ],
            self::Admin => array_values(array_filter(
                Permission::cases(),
                static fn (Permission $permission): bool => ! $permission->isInstallationScoped(),
            )),
        };
    }
}
