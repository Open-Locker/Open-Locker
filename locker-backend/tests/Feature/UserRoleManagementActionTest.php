<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Aggregates\UserRoleAggregate;
use App\Enums\OrganizationRole;
use App\Enums\Permission;
use App\Enums\Role;
use App\Exceptions\OrganizationMismatchException;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Models\User;
use App\Services\OrganizationMembershipService;
use App\Services\UserAdministrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\MakesManagers;
use Tests\TestCase;

class UserRoleManagementActionTest extends TestCase
{
    use MakesManagers;
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->makeAdmin();

        return $admin;
    }

    private function grantRole(User $user, string $role): void
    {
        UserRoleAggregate::retrieve(UserRoleAggregate::aggregateUuidFor($user->id))
            ->grantRole($user->id, $role, null, now())
            ->persist();
        $user->flushPermissionCache();
    }

    public function test_admin_can_promote_user_to_manager_and_admin_and_demote_back(): void
    {
        $admin = $this->admin();
        $target = User::factory()->create();

        $component = Livewire::actingAs($admin)
            ->test(EditUser::class, ['record' => $target->getRouteKey()]);

        $component->callAction('changeRole', data: ['role' => OrganizationRole::Manager->value])
            ->assertHasNoActionErrors();
        $this->assertSame([], $target->fresh()->roleNames());
        $this->assertTrue($target->fresh()->isManagerOfOrganization($target->organizationIds()[0]));

        $component->callAction('changeRole', data: ['role' => Role::PlatformAdmin->value])
            ->assertHasNoActionErrors();
        $this->assertSame([Role::PlatformAdmin->value], $target->fresh()->roleNames());

        $component->callAction('changeRole', data: ['role' => Role::User->value])
            ->assertHasNoActionErrors();
        $this->assertSame([], $target->fresh()->roleNames());
        $this->assertSame([], $target->fresh()->organizationIdsWithPermission(Permission::PanelAccess));
    }

    public function test_current_role_is_preselected(): void
    {
        $admin = $this->admin();
        $manager = $this->makeManager();

        Livewire::actingAs($admin)
            ->test(EditUser::class, ['record' => $manager->getRouteKey()])
            ->mountAction('changeRole')
            ->assertActionDataSet(['role' => OrganizationRole::Manager->value]);
    }

    public function test_legacy_multi_role_user_is_normalized_to_the_selected_role(): void
    {
        $admin = $this->admin();
        $target = User::factory()->create();
        $this->grantRole($target, Role::LEGACY_MANAGER);
        $this->grantRole($target, Role::PlatformAdmin->value);

        Livewire::actingAs($admin)
            ->test(EditUser::class, ['record' => $target->getRouteKey()])
            ->callAction('changeRole', data: ['role' => Role::User->value])
            ->assertHasNoActionErrors();

        $this->assertSame([], $target->fresh()->roleNames());
    }

    public function test_last_admin_cannot_be_demoted(): void
    {
        $admin = $this->admin();

        Livewire::actingAs($admin)
            ->test(EditUser::class, ['record' => $admin->getRouteKey()])
            ->callAction('changeRole', data: ['role' => Role::User->value])
            ->assertNotified(__('Cannot change role'));

        $this->assertTrue($admin->fresh()->isPlatformAdmin());
    }

    /**
     * With one organization, the manager role is a role in that organization.
     * An account without it cannot get the role, and keeps the role it has.
     */
    public function test_an_account_without_an_organization_cannot_become_a_manager(): void
    {
        $admin = $this->admin();
        $target = User::factory()->withoutOrganization()->create();
        $target->makeAdmin();

        Livewire::actingAs($admin)
            ->test(EditUser::class, ['record' => $target->getRouteKey()])
            ->callAction('changeRole', data: ['role' => OrganizationRole::Manager->value])
            ->assertHasActionErrors(['role']);
        $this->assertTrue($target->fresh()->isPlatformAdmin());

        $this->assertThrows(
            fn () => app(UserAdministrationService::class)->changeRole($admin, $target, Role::User, OrganizationRole::Manager),
            OrganizationMismatchException::class,
        );
        $this->assertTrue($target->fresh()->isPlatformAdmin());
    }

    /**
     * The picker has no option for an organization admin. It must not show
     * such a person as a user, because an unchanged save would then take the
     * role away.
     */
    public function test_an_unchanged_save_keeps_the_organization_admin_role(): void
    {
        $admin = $this->admin();
        $target = User::factory()->create();
        $organization = $target->organizations()->sole();
        app(OrganizationMembershipService::class)->changeRole($organization, $target, OrganizationRole::Admin);

        $component = Livewire::actingAs($admin)
            ->test(EditUser::class, ['record' => $target->getRouteKey()]);

        $component->mountAction('changeRole')
            ->assertActionDataSet(['role' => null])
            ->assertMountedActionModalSee(__('This person is an organization admin. The roles User and Manager take that role away.'))
            ->callMountedAction()
            ->assertHasActionErrors(['role' => 'required']);
        $this->assertTrue($target->fresh()->isAdminOfOrganization($organization->id));

        $component->setActionData(['role' => Role::User->value])->callMountedAction()->assertHasNoActionErrors();
        $this->assertFalse($target->fresh()->isAdminOfOrganization($organization->id));
    }
}
