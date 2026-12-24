<?php

declare(strict_types=1);

use App\Aggregates\OrganizationMembershipAggregate;
use App\Aggregates\UserRoleAggregate;
use App\Enums\OrganizationRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADR-0067 decisions 9 and 10: the global `admin` role becomes the global
 * `platform_admin` role plus the `admin` role of the default organization.
 * Both are recorded as events without an actor, so a replay gives the same
 * roles and the audit log shows the change.
 *
 * The old `admin` row stays, deprecated. It gives no rights. A rollback to the previous version still finds its admins.
 *
 * The role values are literals, so this migration still runs after a later
 * release removes the deprecated constant.
 */
return new class extends Migration
{
    public function up(): void
    {
        $organizationId = (int) DB::table('organizations')->where('slug', 'default')->value('id');
        $now = now();

        // A user who already is a platform admin was upgraded before.
        $adminIds = DB::table('user_roles')
            ->where('role', 'admin')
            ->whereNotIn('user_id', DB::table('user_roles')->where('role', 'platform_admin')->select('user_id'))
            ->orderBy('user_id')
            ->pluck('user_id');

        foreach ($adminIds as $adminId) {
            $userId = (int) $adminId;

            UserRoleAggregate::retrieve(UserRoleAggregate::aggregateUuidFor($userId))
                ->grantRole($userId, 'platform_admin', null, $now)
                ->persist();

            // addMember records nothing for a member, and changeRole nothing
            // for an admin.
            OrganizationMembershipAggregate::retrieve(OrganizationMembershipAggregate::aggregateUuidFor($organizationId, $userId))
                ->addMember($organizationId, $userId, null, $now, OrganizationRole::Admin)
                ->changeRole($organizationId, $userId, OrganizationRole::Admin, null, $now)
                ->persist();
        }
    }

    /**
     * Records nothing: stored events are permanent and show in the audit log.
     * The old `admin` rows are still there for the previous version.
     */
    public function down(): void {}
};
