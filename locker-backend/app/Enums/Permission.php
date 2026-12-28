<?php

declare(strict_types=1);

namespace App\Enums;

enum Permission: string
{
    case PanelAccess = 'panel.access';
    case UsersManage = 'users.manage';
    case GroupsManage = 'groups.manage';
    case CompartmentAccessManage = 'compartment.access.manage';
    case CompartmentOpen = 'compartment.open';
    case RolesManage = 'roles.manage';
    case LockerBankConfigure = 'lockerbank.configure';
    case SystemConfigure = 'system.configure';
    case AuditLogView = 'audit.view';
    case AuditLogViewAccess = 'audit.access.view';

    public function description(): string
    {
        return match ($this) {
            self::PanelAccess => 'Allows a user to sign in to the Filament admin panel.',
            self::UsersManage => 'Allows viewing and managing user records; manager mutations are scoped to non-admin users.',
            self::GroupsManage => 'Allows managing groups, memberships, and group compartment access.',
            self::CompartmentAccessManage => 'Allows granting and revoking direct compartment access for users.',
            self::CompartmentOpen => 'Allows operationally opening every compartment of the organization and receiving operational status updates.',
            self::RolesManage => 'Allows granting and revoking user roles.',
            self::LockerBankConfigure => 'Allows changing technical locker-bank configuration like Modbus, provisioning, and heartbeat settings.',
            self::SystemConfigure => 'Allows changing legal and system-wide configuration resources.',
            self::AuditLogView => 'Allows viewing the system-wide audit log.',
            self::AuditLogViewAccess => 'Allows viewing the access entries of the audit log: compartment openings and access changes.',
        };
    }

    /**
     * ADR-0067 decision 10: an installation-scoped permission applies to the
     * whole installation, so only installation roles hold it. An organization
     * admin holds every other permission in the own organization.
     *
     * The audit log is not split by organization (decision 18), so both audit
     * permissions are installation-scoped. roles.manage grants and revokes the
     * installation roles of {@see Role}, so it is installation-scoped too.
     */
    public function isInstallationScoped(): bool
    {
        return match ($this) {
            self::SystemConfigure,
            self::AuditLogView,
            self::AuditLogViewAccess,
            self::RolesManage => true,
            self::PanelAccess,
            self::UsersManage,
            self::GroupsManage,
            self::CompartmentAccessManage,
            self::CompartmentOpen,
            self::LockerBankConfigure => false,
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $permission): string => $permission->value, self::cases());
    }
}
