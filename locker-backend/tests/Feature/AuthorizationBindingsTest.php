<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Aggregates\UserRoleAggregate;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\User;
use App\StorableEvents\UserRoleGranted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\TestCase;

class AuthorizationBindingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_creating_a_user_no_longer_grants_admin(): void
    {
        // Admin used to be granted to whoever happened to be user number one, from
        // any creation path. Nothing creates an administrator implicitly now.
        $first = User::factory()->create();

        $this->assertFalse($first->hasRole(Role::PlatformAdmin->value));
        $this->assertFalse($first->isPlatformAdmin());
        $this->assertSame(0, User::adminRoleCount());
    }

    public function test_bootstrapped_admin_is_granted_through_an_auditable_event(): void
    {
        $admin = User::factory()->create();
        $admin->makeAdmin();

        // The grant is recorded as an auditable event (system actor = null).
        $event = EloquentStoredEvent::query()
            ->where('event_class', UserRoleGranted::class)
            ->where('aggregate_uuid', UserRoleAggregate::aggregateUuidFor($admin->id))
            ->latest('id')
            ->first();

        $this->assertNotNull($event);
        $this->assertSame('platform_admin', $event->event_properties['role']);
        $this->assertNull($event->event_properties['actorUserId']);
    }

    public function test_admin_is_a_super_role_passing_every_permission(): void
    {
        $admin = User::factory()->create();
        $admin->makeAdmin();

        $this->assertTrue($admin->can(Permission::LockerBankConfigure->value));
        $this->assertTrue($admin->can(Permission::SystemConfigure->value));
        $this->assertTrue($admin->can(Permission::RolesManage->value));
    }

    public function test_manager_gets_only_static_catalog_permissions(): void
    {
        $manager = User::factory()->create();

        UserRoleAggregate::retrieve(UserRoleAggregate::aggregateUuidFor($manager->id))
            ->grantRole($manager->id, Role::Manager->value, null, now())
            ->persist();
        $manager->flushPermissionCache();

        $this->assertTrue($manager->can(Permission::CompartmentOpen->value));
        $this->assertTrue($manager->can(Permission::CompartmentAccessManage->value));
        $this->assertFalse($manager->can(Permission::LockerBankConfigure->value));
        $this->assertFalse($manager->can(Permission::RolesManage->value));
        $this->assertFalse($manager->isPlatformAdmin());
    }

    public function test_revoking_a_role_removes_its_permissions(): void
    {
        $user = User::factory()->create();
        $uuid = UserRoleAggregate::aggregateUuidFor($user->id);

        UserRoleAggregate::retrieve($uuid)->grantRole($user->id, Role::Manager->value, null, now())->persist();
        $user->flushPermissionCache();
        $this->assertTrue($user->can(Permission::CompartmentOpen->value));

        UserRoleAggregate::retrieve($uuid)->revokeRole($user->id, Role::Manager->value, null, now())->persist();
        $user->flushPermissionCache();
        $this->assertFalse($user->can(Permission::CompartmentOpen->value));
    }

    public function test_make_admin_records_admin_role_without_legacy_column(): void
    {
        $user = User::factory()->create();
        $this->assertFalse($user->isPlatformAdmin());
        $this->assertFalse(Schema::hasColumn('users', 'is_admin_since'));

        $user->makeAdmin();

        $this->assertTrue($user->fresh()->hasRole(Role::PlatformAdmin->value));
    }

    public function test_legacy_admin_column_migration_backfills_admin_roles_before_drop(): void
    {
        $legacyAdmin = User::factory()->create();
        $grantedAt = now()->subDay();

        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('is_admin_since')->nullable();
        });

        DB::table('users')
            ->where('id', $legacyAdmin->id)
            ->update(['is_admin_since' => $grantedAt]);

        $this->assertFalse($legacyAdmin->fresh()->hasRole('admin'));
        $this->assertDatabaseMissing('user_roles', [
            'user_id' => $legacyAdmin->id,
            'role' => 'admin',
        ]);

        $migration = require database_path('migrations/2026_07_11_000001_backfill_admin_roles_and_drop_is_admin_since.php');
        $migration->up();

        $this->assertFalse(Schema::hasColumn('users', 'is_admin_since'));
        $this->assertTrue($legacyAdmin->fresh()->hasRole('admin'));
        $this->assertDatabaseHas('user_roles', [
            'user_id' => $legacyAdmin->id,
            'role' => 'admin',
        ]);
        $this->assertDatabaseHas('stored_events', [
            'aggregate_uuid' => UserRoleAggregate::aggregateUuidFor($legacyAdmin->id),
            'event_class' => UserRoleGranted::class,
        ]);
    }

    public function test_last_admin_delete_guard_uses_user_roles(): void
    {
        $admin = User::factory()->create();
        $admin->makeAdmin();

        $this->assertFalse($admin->delete());
        $this->assertDatabaseHas('users', [
            'id' => $admin->id,
        ]);
    }
}
