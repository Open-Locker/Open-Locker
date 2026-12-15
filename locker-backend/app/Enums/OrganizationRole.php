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
    case Admin = 'admin';

    /**
     * Permissions this role holds inside its own organization.
     *
     * Walking skeleton: an organization admin manages only the locker banks of
     * its organization. Other screens are not scoped to an organization yet, so
     * their permissions stay installation roles.
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Member => [],
            self::Admin => [
                Permission::PanelAccess,
                Permission::LockerBankConfigure,
            ],
        };
    }
}
