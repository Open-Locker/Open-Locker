<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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

    protected function tearDown(): void
    {
        Artisan::call('migrate:fresh', ['--force' => true]);

        parent::tearDown();
    }
}
