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
 * the schema of that time, and the locker bank backfill of December.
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

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));

        $defaultId = DB::table('organizations')->where('slug', 'default')->value('id');
        $this->assertDatabaseHas('organization_user', ['user_id' => $userId, 'organization_id' => $defaultId, 'role' => 'member']);
        $this->assertDatabaseHas('locker_banks', ['name' => 'Bahnhof', 'organization_id' => $defaultId]);
    }

    protected function tearDown(): void
    {
        Artisan::call('migrate:fresh', ['--force' => true]);

        parent::tearDown();
    }
}
