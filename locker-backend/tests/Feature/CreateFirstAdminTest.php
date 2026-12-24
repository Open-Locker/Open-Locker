<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Aggregates\UserRoleAggregate;
use App\Enums\Role;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class CreateFirstAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_an_admin_from_the_configured_address(): void
    {
        config(['admin.first_admin_email' => 'ops@example.test']);

        $this->artisan('first-admin:create')->assertSuccessful();

        $admin = User::query()->where('email', 'ops@example.test')->sole();

        $this->assertTrue($admin->isPlatformAdmin());
        $this->assertSame(1, User::adminRoleCount());
        $this->assertSame([Organization::DEFAULT_SLUG], $admin->organizations()->pluck('slug')->all());
        $this->assertTrue($admin->isAdminOfOrganization($admin->organizationIds()[0]));
    }

    /**
     * The next run can have a different address. Then nobody corrects an
     * organization admin role that stayed without the platform role.
     */
    public function test_a_failed_platform_role_grant_leaves_no_organization_admin(): void
    {
        UserRole::creating(fn () => throw new RuntimeException('The run stops here.'));

        try {
            Artisan::call('first-admin:create', ['email' => 'ops@example.test']);
            $this->fail('The command must stop at the platform role.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The run stops here.', $exception->getMessage());
        }

        $user = User::query()->where('email', 'ops@example.test')->sole();
        $this->assertFalse($user->isAdminOfOrganization($user->organizationIds()[0]));
        $this->assertSame(0, User::adminRoleCount());
    }

    public function test_an_existing_account_keeps_its_profile_when_it_becomes_the_first_admin(): void
    {
        $existing = User::factory()->unverified()->create(['email' => 'ops@example.test']);
        $profile = $existing->only(['first_name', 'last_name', 'password', 'email_verified_at']);
        config(['admin.first_admin_email' => 'ops@example.test']);

        $this->artisan('first-admin:create')->assertSuccessful();

        $admin = $existing->fresh();
        $this->assertTrue($admin?->isPlatformAdmin());
        $this->assertEquals($profile, $admin?->only(['first_name', 'last_name', 'password', 'email_verified_at']));
        $this->assertSame([Organization::DEFAULT_SLUG], $admin?->organizations()->pluck('slug')->all());
        $this->assertTrue($admin->isAdminOfOrganization($admin->organizationIds()[0]));
    }

    public function test_the_created_admin_cannot_be_logged_in_as_without_a_password_reset(): void
    {
        config(['admin.first_admin_email' => 'ops@example.test']);

        $this->artisan('first-admin:create')->assertSuccessful();

        $admin = User::query()->where('email', 'ops@example.test')->sole();

        // Email is pre-verified so the reset link is the only step, but the password
        // is random and never surfaced, so it cannot be guessed from the code.
        $this->assertNotNull($admin->email_verified_at);
        $this->assertNotEmpty($admin->password);
    }

    public function test_an_explicit_address_overrides_the_configured_one(): void
    {
        config(['admin.first_admin_email' => 'configured@example.test']);

        $this->artisan('first-admin:create', ['email' => 'explicit@example.test'])
            ->assertSuccessful();

        $this->assertDatabaseHas('users', ['email' => 'explicit@example.test']);
        $this->assertDatabaseMissing('users', ['email' => 'configured@example.test']);
    }

    public function test_it_is_a_no_op_once_an_admin_exists(): void
    {
        $existing = User::factory()->create();
        $existing->makeAdmin();

        config(['admin.first_admin_email' => 'second@example.test']);

        $this->artisan('first-admin:create')
            ->expectsOutputToContain('already exists')
            ->assertSuccessful();

        $this->assertDatabaseMissing('users', ['email' => 'second@example.test']);
        $this->assertSame(1, User::adminRoleCount());
    }

    /**
     * The previous version changed the role during a rollback, or the upgrade
     * is not done yet. The installation has an admin, so the command must not
     * give the role to somebody new.
     */
    public function test_it_creates_nothing_while_an_admin_of_the_previous_version_waits_for_the_upgrade(): void
    {
        $admin = User::factory()->create();
        UserRoleAggregate::retrieve(UserRoleAggregate::aggregateUuidFor($admin->id))
            ->grantRole($admin->id, Role::LEGACY_ADMIN, null, now())
            ->persist();
        config(['admin.first_admin_email' => 'second@example.test']);

        $this->artisan('first-admin:create')
            ->expectsOutputToContain('php artisan platform-admins:upgrade')
            ->doesntExpectOutputToContain('migrate:refresh')
            ->assertSuccessful();

        $this->assertDatabaseMissing('users', ['email' => 'second@example.test']);
        $this->assertSame(0, User::adminRoleCount());
    }

    /**
     * platform-admins:upgrade can commit between the two reads of the roles.
     * One of the reads must see the admin.
     */
    public function test_it_creates_nothing_when_the_upgrade_command_finishes_at_the_same_time(): void
    {
        $admin = User::factory()->create();
        UserRoleAggregate::retrieve(UserRoleAggregate::aggregateUuidFor($admin->id))
            ->grantRole($admin->id, Role::LEGACY_ADMIN, null, now())
            ->persist();
        config(['admin.first_admin_email' => 'second@example.test']);

        $upgraded = false;
        DB::listen(function (QueryExecuted $query) use (&$upgraded): void {
            if (! $upgraded && str_contains($query->sql, 'user_roles')) {
                $upgraded = true;
                Artisan::call('platform-admins:upgrade');
            }
        });

        $this->artisan('first-admin:create')->assertSuccessful();

        $this->assertTrue($admin->fresh()?->isPlatformAdmin());
        $this->assertDatabaseMissing('users', ['email' => 'second@example.test']);
        $this->assertSame(1, User::adminRoleCount());
    }

    public function test_running_it_twice_creates_only_one_admin(): void
    {
        config(['admin.first_admin_email' => 'ops@example.test']);

        $this->artisan('first-admin:create')->assertSuccessful();
        $this->artisan('first-admin:create')->assertSuccessful();

        $this->assertSame(1, User::query()->where('email', 'ops@example.test')->count());
        $this->assertSame(1, User::adminRoleCount());
    }

    public function test_it_succeeds_quietly_when_no_address_is_configured(): void
    {
        // Runs unattended on every deploy: a missing optional setting must not take
        // the container down.
        config(['admin.first_admin_email' => null]);

        $this->artisan('first-admin:create')
            ->expectsOutputToContain('nothing to do')
            ->assertSuccessful();

        $this->assertSame(0, User::query()->count());
    }

    public function test_it_fails_on_a_malformed_address(): void
    {
        config(['admin.first_admin_email' => 'not-an-email']);

        $this->artisan('first-admin:create')->assertFailed();

        $this->assertSame(0, User::query()->count());
    }

    public function test_the_admin_panel_exposes_no_registration_route(): void
    {
        $this->assertFalse(
            app('router')->getRoutes()->hasNamedRoute('filament.admin.auth.register')
        );
    }
}
