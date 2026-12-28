<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Aggregates\CompartmentAccessAggregate;
use App\Aggregates\GroupAggregate;
use App\Aggregates\OrganizationMembershipAggregate;
use App\Aggregates\UserRoleAggregate;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\User;
use App\Projectors\CompartmentAccessProjector;
use App\Projectors\GroupProjector;
use App\StorableEvents\CompartmentAccessRevoked;
use App\StorableEvents\GroupCompartmentAccessRevoked;
use App\StorableEvents\UserRemovedFromGroup;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Spatie\EventSourcing\Facades\Projectionist;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\TestCase;

/**
 * An installation on backend-v1.0.0-beta.1, the oldest release, has users and
 * locker banks but no organizations. Its upgrade runs the October membership
 * backfill, which records events and replays the membership projector against
 * the schema of that time, and the locker bank and compartment backfills of
 * December.
 *
 * An installation on backend-v1.0.0-beta.2 already has memberships, but no
 * role column. Its upgrade runs the role migration after migrations with a
 * later date. Compartments get the organization of their locker bank.
 *
 * An installation on the release before #489 can have grants of users who
 * are not members of the organization of the compartment or group, and group
 * grants across organizations. The upgrade revokes them through events.
 *
 * Each global admin becomes platform admin and admin of the default
 * organization (#485). Each global manager becomes manager of the default
 * organization (#491).
 *
 * The test runs outside a transaction, because a later migration uses
 * DROP INDEX CONCURRENTLY. It ends with migrate:fresh, the clean state that
 * RefreshDatabase gives the other tests.
 */
class OrganizationMigrationUpgradeTest extends TestCase
{
    public function test_an_installation_with_users_upgrades_from_before_organizations(): void
    {
        // The last migration of backend-v1.0.0-beta.1.
        $laterMigrations = DB::table('migrations')->where('migration', '>', '2026_08_22_000001_add_revoked_at_to_mqtt_users_table')->count();
        Artisan::call('migrate:rollback', ['--step' => $laterMigrations, '--force' => true]);

        $userId = DB::table('users')->insertGetId([
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
            'password' => 'x',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('locker_banks')->insert([
            'id' => '0193a5f0-0000-7000-8000-000000000001',
            'name' => 'Bahnhof',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('compartments')->insert([
            'id' => '0193a5f0-0000-7000-8000-000000000011',
            'locker_bank_id' => '0193a5f0-0000-7000-8000-000000000001',
            'number' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $compartmentId = '0193a5f0-0000-7000-8000-000000000011';
        $groupId = '0193a5f0-0000-7000-8000-000000000021';
        DB::table('groups')->insert(['id' => $groupId, 'name' => 'Hausmeister', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('group_user')->insert(['group_id' => $groupId, 'user_id' => $userId, 'added_at' => now()]);
        DB::table('group_compartment_accesses')->insert(['group_id' => $groupId, 'compartment_id' => $compartmentId, 'granted_at' => now()]);
        DB::table('user_group_compartment_accesses')->insert(['user_id' => $userId, 'compartment_id' => $compartmentId, 'group_id' => $groupId]);
        DB::table('compartment_accesses')->insert(['user_id' => $userId, 'compartment_id' => $compartmentId, 'granted_at' => now()]);

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));

        $defaultId = DB::table('organizations')->where('slug', 'default')->value('id');
        $this->assertDatabaseHas('organization_user', ['user_id' => $userId, 'organization_id' => $defaultId, 'role' => 'member']);
        $this->assertDatabaseHas('locker_banks', ['name' => 'Bahnhof', 'organization_id' => $defaultId]);
        $this->assertDatabaseHas('compartments', ['id' => $compartmentId, 'organization_id' => $defaultId]);

        // #489: the backfill makes the user a member, so the grants stay active.
        $this->assertDatabaseHas('groups', ['id' => $groupId, 'organization_id' => $defaultId, 'archived_at' => null]);
        $this->assertDatabaseHas('group_user', ['group_id' => $groupId, 'user_id' => $userId, 'organization_id' => $defaultId, 'revoked_at' => null]);
        $this->assertDatabaseHas('group_compartment_accesses', ['group_id' => $groupId, 'compartment_id' => $compartmentId, 'organization_id' => $defaultId, 'revoked_at' => null]);
        $this->assertDatabaseHas('user_group_compartment_accesses', ['user_id' => $userId, 'compartment_id' => $compartmentId, 'group_id' => $groupId]);
        $this->assertDatabaseHas('compartment_accesses', ['user_id' => $userId, 'compartment_id' => $compartmentId, 'organization_id' => $defaultId, 'revoked_at' => null]);
        $this->assertDatabaseMissing('stored_events', ['event_class' => CompartmentAccessRevoked::class]);
        $this->assertDatabaseMissing('stored_events', ['event_class' => GroupCompartmentAccessRevoked::class]);
        $this->assertDatabaseMissing('stored_events', ['event_class' => UserRemovedFromGroup::class]);
    }

    public function test_an_installation_with_memberships_upgrades_from_beta_2(): void
    {
        // The migrations that backend-v1.0.0-beta.2 does not have, newest first.
        foreach ([
            '2026_12_22_000001_add_organization_id_to_groups_and_grants',
            '2026_12_21_000001_add_organization_id_to_compartments_table',
            '2026_12_15_000002_add_organization_id_to_locker_banks_table',
            '2026_12_09_000001_create_privacy_policy_versions_table',
            '2026_10_14_000002_extend_organization_user_table_with_role',
        ] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->down();
            DB::table('migrations')->where('migration', $migration)->delete();
        }

        $defaultId = DB::table('organizations')->where('slug', 'default')->value('id');
        $userId = DB::table('users')->insertGetId([
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
            'password' => 'x',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('organization_user')->insert(['organization_id' => $defaultId, 'user_id' => $userId, 'joined_at' => now()]);
        DB::table('locker_banks')->insert([
            'id' => '0193a5f0-0000-7000-8000-000000000002',
            'name' => 'Rathaus',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('compartments')->insert([
            'id' => '0193a5f0-0000-7000-8000-000000000012',
            'locker_bank_id' => '0193a5f0-0000-7000-8000-000000000002',
            'number' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));

        $this->assertDatabaseHas('organization_user', ['user_id' => $userId, 'organization_id' => $defaultId, 'role' => 'member']);
        $this->assertDatabaseHas('locker_banks', ['name' => 'Rathaus', 'organization_id' => $defaultId]);
        $this->assertDatabaseHas('compartments', ['id' => '0193a5f0-0000-7000-8000-000000000012', 'organization_id' => $defaultId]);
    }

    /**
     * #489: a grant or a group membership of a non-member gave no access
     * before. The upgrade records a revoke event without an actor for each
     * and keeps the rows. A group grant across organizations breaks a foreign
     * key, so the upgrade also deletes it. A full replay gives the same rows.
     */
    public function test_the_upgrade_revokes_grants_of_non_members_and_a_replay_gives_the_same_rows(): void
    {
        // Roll back this migration and every later one. The migration records
        // events through today's projectors. If a later migration makes them
        // write columns that this migration does not know, the test fails.
        $laterMigrations = DB::table('migrations')->where('migration', '>=', '2026_12_22_000001_add_organization_id_to_groups_and_grants')->count();
        Artisan::call('migrate:rollback', ['--step' => $laterMigrations, '--force' => true]);

        $defaultId = (int) DB::table('organizations')->where('slug', 'default')->value('id');
        $organizationB = (int) DB::table('organizations')->insertGetId(['name' => 'Stadtwerke', 'slug' => 'stadtwerke', 'created_at' => now(), 'updated_at' => now()]);
        $memberA = $this->user('ada@example.com');
        $memberB = $this->user('grace@example.com');
        $compartmentA = $this->compartmentIn($defaultId, '0193a5f0-0000-7000-8000-000000000003');
        $compartmentB = $this->compartmentIn($organizationB, '0193a5f0-0000-7000-8000-000000000004');
        $groupId = '0193a5f0-0000-7000-8000-000000000020';

        // The events and rows that the code before #489 wrote. The projectors
        // of today cannot write to the old schema, so the test writes the rows.
        Projectionist::withoutEventHandlers([GroupProjector::class, CompartmentAccessProjector::class]);
        GroupAggregate::retrieve($groupId)
            ->createGroup($groupId, 'Hausmeister', null, $memberA, now())
            ->addUser($groupId, $memberA, $memberA, now())
            ->addUser($groupId, $memberB, $memberA, now())
            ->grantCompartmentAccess($groupId, $compartmentA, $memberA, now())
            ->grantCompartmentAccess($groupId, $compartmentB, $memberA, now())
            ->persist();
        DB::table('groups')->insert(['id' => $groupId, 'name' => 'Hausmeister', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$compartmentA, $compartmentB] as $compartmentId) {
            CompartmentAccessAggregate::retrieve(CompartmentAccessAggregate::aggregateUuidFor($memberA, $compartmentId))
                ->grantAccess($memberA, $memberA, $compartmentId, now())
                ->persist();
            DB::table('compartment_accesses')->insert(['user_id' => $memberA, 'compartment_id' => $compartmentId, 'granted_at' => now()]);
            DB::table('group_compartment_accesses')->insert(['group_id' => $groupId, 'compartment_id' => $compartmentId, 'granted_at' => now()]);
            foreach ([$memberA, $memberB] as $userId) {
                DB::table('user_group_compartment_accesses')->insert(['user_id' => $userId, 'compartment_id' => $compartmentId, 'group_id' => $groupId]);
            }
        }
        foreach ([$memberA, $memberB] as $userId) {
            DB::table('group_user')->insert(['group_id' => $groupId, 'user_id' => $userId, 'added_at' => now()]);
        }
        Projectionist::addProjector(GroupProjector::class);
        Projectionist::addProjector(CompartmentAccessProjector::class);

        // The membership events come after the grant events, as in the
        // backfill of backend-v1.0.0-beta.2.1.
        $this->addMember($defaultId, $memberA);
        $this->addMember($organizationB, $memberB);

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));

        $this->assertUpgradedGrants($groupId, $memberA, $memberB, $compartmentA, $compartmentB, $defaultId, $organizationB);
        foreach ([CompartmentAccessRevoked::class, GroupCompartmentAccessRevoked::class, UserRemovedFromGroup::class] as $eventClass) {
            $events = EloquentStoredEvent::query()->where('event_class', $eventClass)->get();
            $this->assertCount(1, $events, $eventClass);
            $this->assertNull($events->first()?->event_properties['actorUserId'], $eventClass);
        }
        $live = $this->grantRows();

        // A rebuild of every projection into empty tables.
        foreach (['user_group_compartment_accesses', 'group_compartment_accesses', 'group_user', 'compartment_accesses', 'groups'] as $table) {
            DB::table($table)->delete();
        }
        $this->assertSame(0, Artisan::call('event-sourcing:replay', ['--force' => true]));

        $this->assertEquals($live, $this->grantRows());
        $this->assertUpgradedGrants($groupId, $memberA, $memberB, $compartmentA, $compartmentB, $defaultId, $organizationB);
    }

    /**
     * #485: each global admin of the oldest release becomes platform admin and
     * admin of the default organization. A full replay gives the same roles,
     * also when a role holder or the actor of a grant was deleted before.
     */
    public function test_the_upgrade_makes_each_admin_a_platform_admin_and_a_replay_gives_the_same_roles(): void
    {
        $laterMigrations = DB::table('migrations')->where('migration', '>', '2026_08_22_000001_add_revoked_at_to_mqtt_users_table')->count();
        Artisan::call('migrate:rollback', ['--step' => $laterMigrations, '--force' => true]);

        $admin = $this->user('admin@example.com');
        $regrantedAdmin = $this->user('regranted@example.com');
        $formerAdmin = $this->user('former@example.com');
        $manager = $this->user('manager@example.com');
        $adminAndManager = $this->user('both@example.com');
        $formerManager = $this->user('former-manager@example.com');
        $plainUser = $this->user('plain@example.com');
        $deletedAdmin = $this->user('deleted@example.com');
        $roles = static fn (int $userId): UserRoleAggregate => UserRoleAggregate::retrieve(UserRoleAggregate::aggregateUuidFor($userId));
        $roles($deletedAdmin)->grantRole($deletedAdmin, 'admin', null, now())->persist();
        $roles($admin)->grantRole($admin, 'admin', $deletedAdmin, now())->persist();
        $roles($regrantedAdmin)
            ->grantRole($regrantedAdmin, 'admin', $admin, now())
            ->revokeRole($regrantedAdmin, 'admin', $admin, now())
            ->grantRole($regrantedAdmin, 'admin', $admin, now())
            ->persist();
        $roles($formerAdmin)
            ->grantRole($formerAdmin, 'admin', $admin, now())
            ->revokeRole($formerAdmin, 'admin', $admin, now())
            ->persist();
        $roles($manager)->grantRole($manager, 'manager', $admin, now())->persist();
        $roles($adminAndManager)
            ->grantRole($adminAndManager, 'manager', $admin, now())
            ->grantRole($adminAndManager, 'admin', $admin, now())
            ->persist();
        $roles($formerManager)
            ->grantRole($formerManager, 'manager', $admin, now())
            ->revokeRole($formerManager, 'manager', $admin, now())
            ->persist();
        DB::table('users')->where('id', $deletedAdmin)->delete();

        // An operator can run first-admin:create before the migrations are
        // done. The installation has an admin, so nobody new gets the role.
        $this->assertFirstAdminCommandChangesNothing();

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));

        $live = $this->roleRows();
        $platformAdmins = DB::table('user_roles')->where('role', 'platform_admin')->orderBy('user_id')->pluck('user_id')->all();
        $this->assertSame([$admin, $regrantedAdmin, $adminAndManager], $platformAdmins);
        $this->assertSame(
            [$admin => 'admin', $regrantedAdmin => 'admin', $formerAdmin => 'member', $manager => 'manager', $adminAndManager => 'admin', $formerManager => 'member', $plainUser => 'member'],
            DB::table('organization_user')->orderBy('user_id')->pluck('role', 'user_id')->all(),
        );
        foreach ([$admin, $regrantedAdmin, $adminAndManager] as $userId) {
            $user = User::query()->findOrFail($userId);
            foreach (Permission::cases() as $permission) {
                $this->assertTrue($user->can($permission->value), $permission->value);
            }
        }
        $this->assertFalse(User::query()->findOrFail($formerAdmin)->can(Permission::PanelAccess->value));

        $this->assertFirstAdminCommandChangesNothing();

        // The deprecated rows stay for a rollback to the previous version.
        $this->assertSame([$admin, $regrantedAdmin, $adminAndManager], DB::table('user_roles')->where('role', Role::LEGACY_ADMIN)->orderBy('user_id')->pluck('user_id')->all());
        $this->assertSame([$manager, $adminAndManager], DB::table('user_roles')->where('role', Role::LEGACY_MANAGER)->orderBy('user_id')->pluck('user_id')->all());

        // A second run records nothing.
        $events = DB::table('stored_events')->count();
        (require database_path('migrations/2026_12_23_000001_make_admins_platform_admins.php'))->up();
        (require database_path('migrations/2026_12_25_000001_make_managers_organization_managers.php'))->up();
        $this->assertSame($events, DB::table('stored_events')->count());

        // Over the live rows, then into empty tables.
        $this->assertSame(0, Artisan::call('event-sourcing:replay', ['--force' => true]));
        $this->assertSame($live, $this->roleRows());
        DB::table('user_roles')->delete();
        DB::table('organization_user')->delete();
        $this->assertSame(0, Artisan::call('event-sourcing:replay', ['--force' => true]));
        $this->assertSame($live, $this->roleRows());
    }

    private function assertFirstAdminCommandChangesNothing(): void
    {
        $counts = static fn (): array => [DB::table('users')->count(), DB::table('user_roles')->count(), DB::table('stored_events')->count()];
        $before = $counts();

        foreach (['new@example.com', 'former@example.com'] as $email) {
            $this->assertSame(0, Artisan::call('first-admin:create', ['email' => $email]));
        }

        $this->assertSame($before, $counts());
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function roleRows(): array
    {
        $rows = static fn (string $table, array $columns): array => array_values(DB::table($table)
            ->orderBy('user_id')->orderBy('role')->get($columns)
            ->map(static fn (object $row): array => (array) $row)
            ->all());

        return [
            'user_roles' => $rows('user_roles', ['user_id', 'role', 'granted_by_user_id', 'granted_at']),
            'organization_user' => $rows('organization_user', ['user_id', 'organization_id', 'role', 'added_by_user_id', 'joined_at']),
        ];
    }

    private function assertUpgradedGrants(string $groupId, int $memberA, int $memberB, string $compartmentA, string $compartmentB, int $defaultId, int $organizationB): void
    {
        $this->assertDatabaseHas('organization_user', ['user_id' => $memberA, 'organization_id' => $defaultId]);
        $this->assertDatabaseHas('organization_user', ['user_id' => $memberB, 'organization_id' => $organizationB]);
        $this->assertDatabaseHas('compartment_accesses', ['user_id' => $memberA, 'compartment_id' => $compartmentA, 'organization_id' => $defaultId, 'revoked_at' => null]);
        $this->assertDatabaseHas('compartment_accesses', ['user_id' => $memberA, 'compartment_id' => $compartmentB, 'organization_id' => $organizationB, 'revoked_by_user_id' => null]);
        $this->assertDatabaseMissing('compartment_accesses', ['compartment_id' => $compartmentB, 'revoked_at' => null]);
        $this->assertDatabaseHas('group_compartment_accesses', ['group_id' => $groupId, 'compartment_id' => $compartmentA, 'organization_id' => $defaultId, 'revoked_at' => null]);
        $this->assertDatabaseMissing('group_compartment_accesses', ['compartment_id' => $compartmentB]);
        $this->assertDatabaseHas('group_user', ['group_id' => $groupId, 'user_id' => $memberA, 'organization_id' => $defaultId, 'revoked_at' => null]);
        $this->assertDatabaseHas('group_user', ['group_id' => $groupId, 'user_id' => $memberB, 'organization_id' => $defaultId, 'removed_by_user_id' => null]);
        $this->assertDatabaseMissing('group_user', ['user_id' => $memberB, 'revoked_at' => null]);
        $this->assertSame(
            [[$memberA, $compartmentA]],
            DB::table('user_group_compartment_accesses')->get()->map(fn (object $row): array => [(int) $row->user_id, (string) $row->compartment_id])->all(),
        );
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function grantRows(): array
    {
        $rows = [];

        foreach ([
            'groups' => ['id', 'organization_id', 'archived_at'],
            'group_user' => ['group_id', 'user_id', 'organization_id', 'revoked_at', 'removed_by_user_id'],
            'group_compartment_accesses' => ['group_id', 'compartment_id', 'organization_id', 'revoked_at', 'revoked_by_user_id'],
            'compartment_accesses' => ['user_id', 'compartment_id', 'organization_id', 'revoked_at', 'revoked_by_user_id'],
            'user_group_compartment_accesses' => ['user_id', 'compartment_id', 'group_id'],
        ] as $table => $columns) {
            $rows[$table] = DB::table($table)->orderBy($columns[0])->orderBy($columns[1])->get($columns)
                ->map(fn (object $row): array => (array) $row)
                ->all();
        }

        return $rows;
    }

    private function user(string $email): int
    {
        return (int) DB::table('users')->insertGetId([
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => $email,
            'password' => 'x',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function addMember(int $organizationId, int $userId): void
    {
        OrganizationMembershipAggregate::retrieve(OrganizationMembershipAggregate::aggregateUuidFor($organizationId, $userId))
            ->addMember($organizationId, $userId, null, now())
            ->persist();
    }

    private function compartmentIn(int $organizationId, string $bankId): string
    {
        DB::table('locker_banks')->insert(['id' => $bankId, 'name' => 'Bank '.$bankId, 'organization_id' => $organizationId, 'created_at' => now(), 'updated_at' => now()]);
        $compartmentId = substr($bankId, 0, -2).'1'.substr($bankId, -1);
        DB::table('compartments')->insert(['id' => $compartmentId, 'locker_bank_id' => $bankId, 'organization_id' => $organizationId, 'number' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $compartmentId;
    }

    protected function tearDown(): void
    {
        Artisan::call('migrate:fresh', ['--force' => true]);

        parent::tearDown();
    }
}
