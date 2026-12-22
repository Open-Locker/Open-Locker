<?php

declare(strict_types=1);

use App\Aggregates\CompartmentAccessAggregate;
use App\Aggregates\GroupAggregate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-0067 decisions 3 and 7: groups, group memberships, group grants and
 * direct grants belong to one organization. Composite foreign keys make the
 * database refuse a relation across organizations:
 *
 * - a group membership and a group grant need the group in the same
 *   organization,
 * - a group grant and a direct grant need the compartment in the same
 *   organization.
 *
 * No foreign key connects a direct grant or a group membership to the
 * membership organization_user. Revoked rows stay, so such a key would stop
 * the removal of a member. Old grant events also come before the membership
 * events, so a replay would break on it.
 *
 * Existing groups belong to the default organization, which owns all
 * existing data. A grant or group membership of a non-member gives no access
 * today. For each active one, the migration records a revoke event through
 * the aggregate, without an actor, so the audit log shows it. The rows stay,
 * as a replay of the events also gives them. A group grant across
 * organizations breaks a foreign key, so the migration also deletes it. The
 * projector skips it on a replay.
 */
return new class extends Migration
{
    /**
     * @var list<string>
     */
    private const GRANT_TABLES = ['group_user', 'group_compartment_accesses', 'compartment_accesses'];

    public function up(): void
    {
        // A composite foreign key needs a unique key on the referenced columns.
        Schema::table('compartments', function (Blueprint $table): void {
            $table->unique(['id', 'organization_id'], 'compartments_id_organization_unique');
        });

        Schema::table('groups', function (Blueprint $table): void {
            $table->foreignId('organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->index('organization_id');
        });

        DB::table('groups')->update([
            'organization_id' => DB::table('organizations')->where('slug', 'default')->value('id'),
        ]);

        Schema::table('groups', function (Blueprint $table): void {
            $table->foreignId('organization_id')->nullable(false)->change();
            $table->unique(['id', 'organization_id'], 'groups_id_organization_unique');
        });

        foreach (self::GRANT_TABLES as $grantTable) {
            Schema::table($grantTable, function (Blueprint $table): void {
                $table->unsignedBigInteger('organization_id')->nullable();
            });
        }

        DB::table('group_user')->update(['organization_id' => $this->organizationOfGroup('group_user')]);
        DB::table('group_compartment_accesses')->update(['organization_id' => $this->organizationOfGroup('group_compartment_accesses')]);
        DB::table('compartment_accesses')->update([
            'organization_id' => DB::table('compartments')
                ->select('organization_id')
                ->whereColumn('compartments.id', 'compartment_accesses.compartment_id'),
        ]);

        $this->revokeGrantsOfNonMembers();
        $this->revokeAndDeleteGroupGrantsAcrossOrganizations();

        Schema::table('group_user', function (Blueprint $table): void {
            $table->unsignedBigInteger('organization_id')->nullable(false)->change();
            $table->foreign(['group_id', 'organization_id'], 'group_user_group_organization_foreign')
                ->references(['id', 'organization_id'])->on('groups')->cascadeOnDelete();
        });

        Schema::table('group_compartment_accesses', function (Blueprint $table): void {
            $table->unsignedBigInteger('organization_id')->nullable(false)->change();
            $table->foreign(['group_id', 'organization_id'], 'group_compartment_accesses_group_organization_foreign')
                ->references(['id', 'organization_id'])->on('groups')->cascadeOnDelete();
            $table->foreign(['compartment_id', 'organization_id'], 'group_compartment_accesses_compartment_organization_foreign')
                ->references(['id', 'organization_id'])->on('compartments')->cascadeOnDelete();
        });

        Schema::table('compartment_accesses', function (Blueprint $table): void {
            $table->unsignedBigInteger('organization_id')->nullable(false)->change();
            $table->foreign(['compartment_id', 'organization_id'], 'compartment_accesses_compartment_organization_foreign')
                ->references(['id', 'organization_id'])->on('compartments')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('compartment_accesses', function (Blueprint $table): void {
            $table->dropForeign('compartment_accesses_compartment_organization_foreign');
            $table->dropColumn('organization_id');
        });

        Schema::table('group_compartment_accesses', function (Blueprint $table): void {
            $table->dropForeign('group_compartment_accesses_compartment_organization_foreign');
            $table->dropForeign('group_compartment_accesses_group_organization_foreign');
            $table->dropColumn('organization_id');
        });

        Schema::table('group_user', function (Blueprint $table): void {
            $table->dropForeign('group_user_group_organization_foreign');
            $table->dropColumn('organization_id');
        });

        Schema::table('groups', function (Blueprint $table): void {
            $table->dropUnique('groups_id_organization_unique');
            $table->dropForeign(['organization_id']);
            $table->dropIndex(['organization_id']);
            $table->dropColumn('organization_id');
        });

        Schema::table('compartments', function (Blueprint $table): void {
            $table->dropUnique('compartments_id_organization_unique');
        });
    }

    private function organizationOfGroup(string $grantTable): Builder
    {
        return DB::table('groups')
            ->select('organization_id')
            ->whereColumn('groups.id', $grantTable.'.group_id');
    }

    /**
     * Active direct grants and group memberships whose user is not a member
     * of their organization. A direct grant takes the organization of its
     * compartment, and a group membership the organization of its group.
     */
    private function activeOfNonMembers(string $grantTable): Builder
    {
        return DB::table($grantTable)
            ->whereNull('revoked_at')
            ->whereNotExists(fn (Builder $members): Builder => $members
                ->from('organization_user')
                ->whereColumn('organization_user.user_id', $grantTable.'.user_id')
                ->whereColumn('organization_user.organization_id', $grantTable.'.organization_id'));
    }

    private function revokeGrantsOfNonMembers(): void
    {
        $now = now();

        foreach ($this->activeOfNonMembers('compartment_accesses')->get() as $grant) {
            CompartmentAccessAggregate::retrieve(CompartmentAccessAggregate::aggregateUuidFor((int) $grant->user_id, (string) $grant->compartment_id))
                ->revokeAccess(
                    userId: (int) $grant->user_id,
                    actorUserId: null,
                    compartmentUuid: (string) $grant->compartment_id,
                    revokedAt: $now,
                    organizationId: (int) $grant->organization_id,
                )
                ->persist();
        }

        foreach ($this->activeOfNonMembers('group_user')->get() as $membership) {
            GroupAggregate::retrieve((string) $membership->group_id)
                ->removeUser(
                    groupUuid: (string) $membership->group_id,
                    userId: (int) $membership->user_id,
                    actorUserId: null,
                    removedAt: $now,
                    organizationId: (int) $membership->organization_id,
                )
                ->persist();
        }
    }

    /**
     * A group grant takes the organization of its group. If the compartment
     * belongs to another organization, the new foreign key refuses the row.
     */
    private function revokeAndDeleteGroupGrantsAcrossOrganizations(): void
    {
        $acrossOrganizations = fn (): Builder => DB::table('group_compartment_accesses')
            ->whereExists(fn (Builder $compartments): Builder => $compartments
                ->from('compartments')
                ->whereColumn('compartments.id', 'group_compartment_accesses.compartment_id')
                ->whereColumn('compartments.organization_id', '<>', 'group_compartment_accesses.organization_id'));

        foreach ($acrossOrganizations()->whereNull('revoked_at')->get() as $grant) {
            GroupAggregate::retrieve((string) $grant->group_id)
                ->revokeCompartmentAccess(
                    groupUuid: (string) $grant->group_id,
                    compartmentUuid: (string) $grant->compartment_id,
                    actorUserId: null,
                    revokedAt: now(),
                    organizationId: (int) $grant->organization_id,
                )
                ->persist();
        }

        $acrossOrganizations()->delete();
    }
};
