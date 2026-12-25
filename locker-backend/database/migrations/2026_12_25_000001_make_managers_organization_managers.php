<?php

declare(strict_types=1);

use App\Aggregates\OrganizationMembershipAggregate;
use App\Enums\OrganizationRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADR-0067 decision 9: the global `manager` role becomes the `manager` role of
 * the default organization (#491). It is recorded as an event without an
 * actor, so a replay gives the same roles and the audit log shows the change.
 *
 * The old `manager` row stays, deprecated. It gives no rights. A rollback to
 * the previous version still finds its managers.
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

        // An admin of the default organization keeps the higher role.
        $managerIds = DB::table('user_roles')
            ->where('role', 'manager')
            ->whereNotIn('user_id', DB::table('organization_user')
                ->where('organization_id', $organizationId)
                ->whereIn('role', ['manager', 'admin'])
                ->select('user_id'))
            ->orderBy('user_id')
            ->pluck('user_id');

        foreach ($managerIds as $managerId) {
            $userId = (int) $managerId;

            // addMember records nothing for a member, and changeRole nothing
            // for a manager.
            OrganizationMembershipAggregate::retrieve(OrganizationMembershipAggregate::aggregateUuidFor($organizationId, $userId))
                ->addMember($organizationId, $userId, null, $now, OrganizationRole::Manager)
                ->changeRole($organizationId, $userId, OrganizationRole::Manager, null, $now)
                ->persist();
        }
    }

    /**
     * Records nothing: stored events are permanent and show in the audit log.
     * The old `manager` rows are still there for the previous version, which
     * gives no rights for the unknown organization role.
     */
    public function down(): void {}
};
