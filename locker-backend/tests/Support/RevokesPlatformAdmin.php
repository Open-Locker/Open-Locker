<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Aggregates\UserRoleAggregate;
use App\Enums\Role;
use App\Models\User;

trait RevokesPlatformAdmin
{
    /**
     * Revoke the role without the last-admin guard, as a competing request
     * does after its own check. The app has no such path.
     */
    protected function revokePlatformAdmin(User $user): void
    {
        UserRoleAggregate::retrieve(UserRoleAggregate::aggregateUuidFor($user->id))
            ->revokeRole($user->id, Role::PlatformAdmin->value, null, now())
            ->persist();

        $user->flushPermissionCache();
    }
}
