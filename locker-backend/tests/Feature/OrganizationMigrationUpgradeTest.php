<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Aggregates\CompartmentAccessAggregate;
use App\Aggregates\GroupAggregate;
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
 * An installation on the release before #489 can have grants across
 * organizations. The upgrade removes them through revoke events.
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

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));

        $defaultId = DB::table('organizations')->where('slug', 'default')->value('id');
        $this->assertDatabaseHas('organization_user', ['user_id' => $userId, 'organization_id' => $defaultId, 'role' => 'member']);
        $this->assertDatabaseHas('locker_banks', ['name' => 'Bahnhof', 'organization_id' => $defaultId]);
        $this->assertDatabaseHas('compartments', ['id' => '0193a5f0-0000-7000-8000-000000000011', 'organization_id' => $defaultId]);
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
     * #489: a grant across organizations gave no access before. The upgrade
     * records a revoke event without an actor and removes the rows, and a
     * replay of the old grant events does not bring them back.
     */
    public function test_the_upgrade_removes_grants_across_organizations_and_a_replay_keeps_them_out(): void
    {
        $migration = '2026_12_22_000001_add_organization_id_to_groups_and_grants';
        (require database_path('migrations/'.$migration.'.php'))->down();
        DB::table('migrations')->where('migration', $migration)->delete();

        $defaultId = (int) DB::table('organizations')->where('slug', 'default')->value('id');
        $organizationB = (int) DB::table('organizations')->insertGetId(['name' => 'Stadtwerke', 'slug' => 'stadtwerke', 'created_at' => now(), 'updated_at' => now()]);
        $memberA = $this->userIn($defaultId, 'ada@example.com');
        $memberB = $this->userIn($organizationB, 'grace@example.com');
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

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));

        $this->assertGrantsOnlyInsideOneOrganization($groupId, $memberA, $memberB, $compartmentA, $compartmentB, $defaultId);
        foreach ([CompartmentAccessRevoked::class, GroupCompartmentAccessRevoked::class, UserRemovedFromGroup::class] as $eventClass) {
            $events = EloquentStoredEvent::query()->where('event_class', $eventClass)->get();
            $this->assertCount(1, $events, $eventClass);
            $this->assertNull($events->first()?->event_properties['actorUserId'], $eventClass);
        }

        Projectionist::replay(collect([app(GroupProjector::class), app(CompartmentAccessProjector::class)]));

        $this->assertGrantsOnlyInsideOneOrganization($groupId, $memberA, $memberB, $compartmentA, $compartmentB, $defaultId);
    }

    private function assertGrantsOnlyInsideOneOrganization(string $groupId, int $memberA, int $memberB, string $compartmentA, string $compartmentB, int $defaultId): void
    {
        $this->assertDatabaseHas('compartment_accesses', ['user_id' => $memberA, 'compartment_id' => $compartmentA, 'organization_id' => $defaultId, 'revoked_at' => null]);
        $this->assertDatabaseMissing('compartment_accesses', ['compartment_id' => $compartmentB]);
        $this->assertDatabaseHas('group_compartment_accesses', ['group_id' => $groupId, 'compartment_id' => $compartmentA, 'organization_id' => $defaultId, 'revoked_at' => null]);
        $this->assertDatabaseMissing('group_compartment_accesses', ['compartment_id' => $compartmentB]);
        $this->assertDatabaseHas('group_user', ['group_id' => $groupId, 'user_id' => $memberA, 'organization_id' => $defaultId, 'revoked_at' => null]);
        $this->assertDatabaseMissing('group_user', ['user_id' => $memberB]);
        $this->assertSame(
            [[$memberA, $compartmentA]],
            DB::table('user_group_compartment_accesses')->get()->map(fn (object $row): array => [(int) $row->user_id, (string) $row->compartment_id])->all(),
        );
    }

    private function userIn(int $organizationId, string $email): int
    {
        $userId = (int) DB::table('users')->insertGetId([
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => $email,
            'password' => 'x',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('organization_user')->insert(['organization_id' => $organizationId, 'user_id' => $userId, 'joined_at' => now()]);

        return $userId;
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
