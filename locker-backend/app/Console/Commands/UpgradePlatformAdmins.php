<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\OrganizationRole;
use App\Models\Organization;
use App\Models\User;
use App\Services\LastAdminGuard;
use App\Services\OrganizationMembershipService;
use App\Services\OrganizationRoles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Repeats the upgrades of the 2026_12_23 and 2026_12_25 migrations for the
 * admins and managers that an older version made or changed during a rollback
 * (ADR-0067). The migrations run only once, so they do not reach them. They
 * keep their own copy of the steps: they must still run after this command is
 * gone.
 *
 * @deprecated Remove it together with the old `admin` and `manager` values in the Role enum.
 */
class UpgradePlatformAdmins extends Command
{
    /** @var string */
    protected $signature = 'platform-admins:upgrade';

    /** @var string */
    protected $description = 'Give the administrators and managers of an older version their new roles, after a rollback.';

    public function handle(
        OrganizationRoles $organizationRoles,
        OrganizationMembershipService $memberships,
        LastAdminGuard $lastAdminGuard,
    ): int {
        // Read again under the lock of the role changes, so a demotion at the
        // same time is not undone.
        $upgraded = $organizationRoles->deprecatedAdminIds() === [] ? [] : $lastAdminGuard->protect(function () use ($organizationRoles, $memberships): array {
            $default = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
            $admins = User::query()->whereKey($organizationRoles->deprecatedAdminIds())->orderBy('id')->get();

            foreach ($admins as $admin) {
                // The first call adds a user who is not a member, and the
                // second one changes the role of a member.
                $memberships->addMember($default, $admin, null, OrganizationRole::Admin);
                $memberships->changeRole($default, $admin, OrganizationRole::Admin);
                $admin->makeAdmin();
            }

            return $admins->modelKeys();
        });

        $this->info(sprintf('Upgraded %d administrator(s) of an older version to platform administrator.', count($upgraded)));

        // The ids only: container logs must not hold personal data.
        if ($upgraded !== []) {
            $this->line('User ids: '.implode(', ', $upgraded));
        }

        // After the admins, so a user with both old roles stays an admin.
        $managers = $this->upgradeManagers($organizationRoles, $memberships);

        $this->info(sprintf('Upgraded %d manager(s) of an older version to manager of the default organization.', count($managers)));

        if ($managers !== []) {
            $this->line('User ids: '.implode(', ', $managers));
        }

        return self::SUCCESS;
    }

    /**
     * @return list<int>
     */
    private function upgradeManagers(OrganizationRoles $organizationRoles, OrganizationMembershipService $memberships): array
    {
        return DB::transaction(function () use ($organizationRoles, $memberships): array {
            // A role change locks the same rows. Read again under the lock, so
            // a demotion at the same time is not undone.
            User::query()->whereKey($organizationRoles->deprecatedManagerIds())->orderBy('id')->lockForUpdate()->get(['id']);
            $managerIds = $organizationRoles->deprecatedManagerIds();

            if ($managerIds === []) {
                return [];
            }

            $default = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();

            foreach (User::query()->whereKey($managerIds)->orderBy('id')->get() as $manager) {
                $memberships->addMember($default, $manager, null, OrganizationRole::Manager);
                $memberships->changeRole($default, $manager, OrganizationRole::Manager);
            }

            return $managerIds;
        });
    }
}
