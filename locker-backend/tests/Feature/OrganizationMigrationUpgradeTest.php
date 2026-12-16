<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * An installation from before ADR-0067 has users but no organizations. Its
 * upgrade runs the October membership backfill, which records events and
 * replays the membership projector against the schema of that time.
 *
 * The test runs outside a transaction, because a later migration uses
 * DROP INDEX CONCURRENTLY. It ends with migrate:fresh, the clean state that
 * RefreshDatabase gives the other tests.
 */
class OrganizationMigrationUpgradeTest extends TestCase
{
    public function test_an_installation_with_users_upgrades_from_before_organizations(): void
    {
        $laterMigrations = DB::table('migrations')->where('migration', '>=', '2026_10_14_000001')->count();
        Artisan::call('migrate:rollback', ['--step' => $laterMigrations, '--force' => true]);

        $userId = DB::table('users')->insertGetId([
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
            'password' => 'x',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));

        $this->assertDatabaseHas('organization_user', ['user_id' => $userId, 'role' => 'member']);
    }

    protected function tearDown(): void
    {
        Artisan::call('migrate:fresh', ['--force' => true]);

        parent::tearDown();
    }
}
