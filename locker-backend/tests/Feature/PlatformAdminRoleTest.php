<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Aggregates\UserRoleAggregate;
use App\Enums\OrganizationRole;
use App\Enums\Permission;
use App\Enums\Role;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Models\Compartment;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Services\OrganizationContext;
use App\Services\OrganizationMembershipService;
use App\Services\UserAdministrationService;
use App\StorableEvents\UserOrganizationRoleChanged;
use App\Support\Audit\AuditEventPresenter;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\Support\RevokesPlatformAdmin;
use Tests\TestCase;

/**
 * ADR-0067 decisions 9, 10 and 13: only the platform admin holds rights in the
 * whole installation. An organization admin of the default organization is an
 * organization admin like any other.
 */
class PlatformAdminRoleTest extends TestCase
{
    use RefreshDatabase;
    use RevokesPlatformAdmin;

    public function test_only_a_platform_admin_passes_every_check(): void
    {
        $platformAdmin = $this->platformAdmin();
        $organizationAdmin = $this->userWithRoleInDefault(OrganizationRole::Admin);
        $deprecatedAdmin = $this->userWithDeprecatedAdminRole();

        $this->assertTrue($platformAdmin->can('an-ability-without-a-policy'));
        $this->assertFalse($organizationAdmin->can('an-ability-without-a-policy'));
        $this->assertFalse($deprecatedAdmin->can('an-ability-without-a-policy'));

        app(OrganizationContext::class)->set($this->defaultOrganization());
        foreach (Permission::cases() as $permission) {
            $this->assertTrue($platformAdmin->can($permission->value), $permission->value);
            $this->assertSame(! $permission->isInstallationScoped(), $organizationAdmin->can($permission->value), $permission->value);
            $this->assertFalse($deprecatedAdmin->can($permission->value), $permission->value);
        }
    }

    public function test_an_admin_of_the_default_organization_has_no_right_in_another_organization(): void
    {
        config()->set('organizations.multi_organization', true);
        $organizationAdmin = $this->userWithRoleInDefault(OrganizationRole::Admin);
        $other = Organization::query()->create(['name' => 'Stadtwerke', 'slug' => 'stadtwerke']);
        $compartment = Compartment::factory()->for(LockerBank::factory()->create(['organization_id' => $other->id]))->create();

        app(OrganizationContext::class)->set($other);
        foreach (Permission::cases() as $permission) {
            $this->assertFalse($organizationAdmin->can($permission->value), $permission->value);
            $this->assertFalse($organizationAdmin->can($permission->value, $compartment), $permission->value);
        }
        $this->assertFalse($organizationAdmin->canAccessTenant($other));
        $this->assertTrue($this->platformAdmin()->canAccessTenant($other));
    }

    public function test_the_user_api_does_not_return_is_admin(): void
    {
        foreach ([$this->platformAdmin(), $this->userWithRoleInDefault(OrganizationRole::Admin), $this->userWithDeprecatedAdminRole()] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/user')->assertOk()->assertJsonPath('id', $user->id)->assertJsonMissingPath('is_admin');
        }
    }

    public function test_with_one_organization_a_role_change_moves_both_roles(): void
    {
        $actor = $this->platformAdmin();
        $target = User::factory()->create();

        $this->assertTrue($this->changeRole($actor, $target, Role::PlatformAdmin));
        $this->assertTrue($target->isPlatformAdmin());
        $this->assertTrue($target->isAdminOfOrganization($this->defaultOrganization()->id));

        foreach ([OrganizationRole::Manager, OrganizationRole::Member] as $role) {
            $this->changeRole($actor, $target, Role::PlatformAdmin);
            $this->assertTrue(app(UserAdministrationService::class)->changeRole($actor, $target, Role::User, $role));
            $this->assertFalse($target->isAdminAnywhere(), $role->value);
            $this->assertSame($role === OrganizationRole::Manager, $target->isManagerOfOrganization($this->defaultOrganization()->id));
            $this->assertTrue($target->isMemberOfOrganization($this->defaultOrganization()->id));
        }

        $this->assertFalse($target->fresh()?->canAccessPanel(filament()->getPanel('admin')));
    }

    public function test_with_multi_organization_mode_a_role_change_keeps_the_organization_roles(): void
    {
        config()->set('organizations.multi_organization', true);
        $actor = $this->platformAdmin();
        $target = $this->userWithRoleInDefault(OrganizationRole::Admin);
        $target->makeAdmin();
        $member = User::factory()->create();

        Livewire::actingAs($actor)
            ->test(EditUser::class, ['record' => $target->getRouteKey()])
            ->callAction('changeRole', data: ['role' => Role::User->value])
            ->assertNotified(Notification::make()->title(__('Role updated'))->body(__('The roles in the organizations stay the same.'))->success());
        $this->changeRole($actor, $member, Role::PlatformAdmin);

        $this->assertFalse($target->fresh()?->isPlatformAdmin());
        $this->assertTrue($target->fresh()?->isAdminOfOrganization($this->defaultOrganization()->id));
        $this->assertFalse($member->isAdminOfOrganization($this->defaultOrganization()->id));
    }

    public function test_a_refused_demotion_of_the_last_platform_admin_changes_no_role(): void
    {
        $admin = $this->platformAdmin();
        app(OrganizationMembershipService::class)->changeRole($this->defaultOrganization(), $admin, OrganizationRole::Admin);
        // Neither an organization admin nor the deprecated role counts.
        $this->userWithRoleInDefault(OrganizationRole::Admin);
        $this->userWithDeprecatedAdminRole();

        $this->assertFalse($this->changeRole($admin, $admin, Role::User));
        $this->assertFalse(app(UserAdministrationService::class)->deleteUser($admin, $admin));
        $this->assertFalse($admin->fresh()?->delete());

        $this->assertTrue($admin->fresh()?->isPlatformAdmin());
        $this->assertTrue($admin->fresh()?->isAdminOfOrganization($this->defaultOrganization()->id));
    }

    public function test_a_role_change_of_a_user_who_was_just_deleted_records_nothing(): void
    {
        $actor = $this->platformAdmin();
        $target = User::factory()->create();
        User::query()->findOrFail($target->id)->delete();
        $events = EloquentStoredEvent::query()->count();

        try {
            $this->changeRole($actor, $target, Role::PlatformAdmin);
            $this->fail('The role change must not report success.');
        } catch (ModelNotFoundException) {
            $this->assertSame($events, EloquentStoredEvent::query()->count());
        }
    }

    /**
     * After a rollback, the previous version can promote a user to the old
     * role. When it saves the role of an upgraded admin again, it revokes
     * every other role, also `platform_admin`. The command repairs both after
     * the next upgrade (ADR-0067).
     */
    public function test_the_upgrade_command_repairs_the_admins_of_the_previous_version(): void
    {
        $promoted = $this->userWithDeprecatedAdminRole();
        $savedAgain = $this->userWithDeprecatedAdminRole();
        $savedAgain->makeAdmin();
        app(OrganizationMembershipService::class)->changeRole($this->defaultOrganization(), $savedAgain, OrganizationRole::Admin);
        $this->revokePlatformAdmin($savedAgain);
        $organizationAdmin = $this->userWithRoleInDefault(OrganizationRole::Admin);
        $member = User::factory()->create();
        $this->assertSame(0, User::adminRoleCount());

        $this->artisan('platform-admins:upgrade')->expectsOutputToContain('Upgraded 2 ')
            ->expectsOutputToContain("User ids: {$promoted->id}, {$savedAgain->id}")
            ->assertSuccessful();

        foreach ([$promoted->fresh(), $savedAgain->fresh()] as $admin) {
            $this->assertTrue($admin?->isPlatformAdmin());
            $this->assertTrue($admin?->isAdminOfOrganization($this->defaultOrganization()->id));
        }
        $this->assertFalse($organizationAdmin->fresh()?->isPlatformAdmin());
        $this->assertFalse($member->fresh()?->isAdminAnywhere());

        $events = EloquentStoredEvent::query()->count();
        $this->artisan('platform-admins:upgrade')->expectsOutputToContain('Upgraded 0 ')->assertSuccessful();
        $this->assertSame($events, EloquentStoredEvent::query()->count());
    }

    public function test_the_upgrade_command_changes_nothing_without_an_admin_of_the_previous_version(): void
    {
        User::factory()->create();
        $events = EloquentStoredEvent::query()->count();

        $this->artisan('platform-admins:upgrade')->expectsOutputToContain('Upgraded 0 ')->assertSuccessful();

        $this->assertSame($events, EloquentStoredEvent::query()->count());
    }

    public function test_a_demotion_also_removes_the_deprecated_admin_role(): void
    {
        $actor = $this->platformAdmin();
        $upgraded = $this->userWithDeprecatedAdminRole();
        $upgraded->makeAdmin();

        // The same role again keeps the row that a rollback needs.
        $this->changeRole($actor, $upgraded, Role::PlatformAdmin);
        $this->assertEqualsCanonicalizing([Role::LEGACY_ADMIN, Role::PlatformAdmin->value], $upgraded->roleNames());

        $this->changeRole($actor, $upgraded, Role::User);
        $this->assertSame([], $upgraded->roleNames());
    }

    public function test_the_deprecated_admin_role_has_no_badge_and_cannot_be_selected(): void
    {
        $actor = $this->platformAdmin();
        $deprecatedAdmin = $this->userWithDeprecatedAdminRole();

        $this->assertSame([__('User')], UserResource::roleLabels($deprecatedAdmin));
        Livewire::actingAs($actor)
            ->test(EditUser::class, ['record' => $deprecatedAdmin->getRouteKey()])
            ->callAction('changeRole', data: ['role' => Role::LEGACY_ADMIN])
            ->assertHasActionErrors(['role']);
    }

    public function test_the_organization_admin_badge_of_a_platform_admin_shows_only_with_multi_organization_mode(): void
    {
        $admin = $this->platformAdmin();
        app(OrganizationMembershipService::class)->changeRole($this->defaultOrganization(), $admin, OrganizationRole::Admin);
        $this->actingAs($admin);
        filament()->setTenant($this->defaultOrganization());

        $this->assertSame([__('Platform administrator')], UserResource::roleLabels($admin));

        config()->set('organizations.multi_organization', true);
        $this->assertSame([__('Platform administrator'), __('Organization admin')], UserResource::roleLabels($admin));
    }

    public function test_an_organization_role_change_records_one_event_and_only_for_a_member(): void
    {
        $actor = $this->platformAdmin();
        $member = User::factory()->create();
        $stranger = User::factory()->withoutOrganization()->create();
        $joinedAt = $member->organizations()->first()?->getRelationValue('pivot')->joined_at;
        $memberships = app(OrganizationMembershipService::class);

        $memberships->changeRole($this->defaultOrganization(), $member, OrganizationRole::Admin, $actor->id);
        $memberships->changeRole($this->defaultOrganization(), $member, OrganizationRole::Admin, $actor->id);
        $memberships->changeRole($this->defaultOrganization(), $stranger, OrganizationRole::Admin, $actor->id);

        $event = EloquentStoredEvent::query()->where('event_class', UserOrganizationRoleChanged::class)->sole();
        $this->assertSame(
            __(':actor changed the role of :user in organization :organization to :role', [
                'actor' => $actor->fullName(),
                'user' => $member->fullName(),
                'organization' => $this->defaultOrganization()->name,
                'role' => 'admin',
            ]),
            app(AuditEventPresenter::class)->describe($event),
        );
        $this->assertDatabaseHas('organization_user', ['user_id' => $member->id, 'role' => 'admin', 'joined_at' => $joinedAt]);
        $this->assertFalse($stranger->isAdminAnywhere());
    }

    private function changeRole(User $actor, User $target, Role $role): bool
    {
        return app(UserAdministrationService::class)->changeRole($actor, $target, $role);
    }

    private function platformAdmin(): User
    {
        $user = User::factory()->create();
        $user->makeAdmin();

        return $user;
    }

    private function userWithRoleInDefault(OrganizationRole $role): User
    {
        $user = User::factory()->create();
        app(OrganizationMembershipService::class)->changeRole($this->defaultOrganization(), $user, $role);

        return $user;
    }

    private function userWithDeprecatedAdminRole(): User
    {
        $user = User::factory()->create();
        UserRoleAggregate::retrieve(UserRoleAggregate::aggregateUuidFor($user->id))
            ->grantRole($user->id, Role::LEGACY_ADMIN, null, now())
            ->persist();

        return $user;
    }

    private function defaultOrganization(): Organization
    {
        return Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
    }
}
