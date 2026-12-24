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

/**
 * Repeats the upgrade of the 2026_12_23 migration for the admins that an older
 * version made or changed during a rollback (ADR-0067). The migration runs
 * only once, so it does not reach them. It keeps its own copy of the steps:
 * it must still run after this command is gone.
 *
 * @deprecated Remove it together with the old `admin` value in the Role enum.
 */
class UpgradePlatformAdmins extends Command
{
    /** @var string */
    protected $signature = 'platform-admins:upgrade';

    /** @var string */
    protected $description = 'Give the platform administrator role to the administrators of an older version, after a rollback.';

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

        return self::SUCCESS;
    }
}
