<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrganizationRole;
use App\Enums\Permission;
use App\Enums\Role;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Resources\AuditLogResource;
use App\Filament\Resources\CompartmentResource;
use App\Filament\Resources\CompartmentResource\Pages\ViewCompartment;
use App\Filament\Resources\CompartmentResource\RelationManagers\UserAccessesRelationManager;
use App\Filament\Resources\GroupResource;
use App\Filament\Resources\GroupResource\Pages\EditGroup;
use App\Filament\Resources\GroupResource\RelationManagers\MembersRelationManager;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Filament\Resources\UserResource\RelationManagers\CompartmentAccessesRelationManager;
use App\Filament\Resources\UserResource\RelationManagers\GroupMembershipsRelationManager;
use App\Filament\Support\AccessPickerOptions;
use App\Models\Compartment;
use App\Models\CompartmentAccess;
use App\Models\Group;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserRole;
use App\Notifications\Auth\WebVerifyEmailNotification;
use App\Services\CompartmentAccessService;
use App\Services\CompartmentService;
use App\Services\GroupAccessService;
use App\Services\OrganizationContext;
use App\Services\OrganizationMembershipService;
use App\Services\UserAdministrationService;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\Notifications\VerifyEmail;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Livewire\Livewire;
use PhpMqtt\Client\Facades\MQTT;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Fakes\FakeMqttClient;
use Tests\TestCase;

/**
 * Multi-org 3.1 (#490): an organization admin manages users, groups and
 * access of the own organization only (ADR-0067 decisions 10, 17, 18, 20).
 */
class OrganizationPanelScopingTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organizationA;

    private Organization $organizationB;

    private User $adminB;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('organizations.multi_organization', true);
        Filament::setCurrentPanel('admin');

        $this->organizationA = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
        $this->organizationB = Organization::query()->create(['name' => 'Stadtwerke', 'slug' => 'stadtwerke']);
        $this->adminB = User::factory()->withoutOrganization()->create();
        app(OrganizationMembershipService::class)->addMember($this->organizationB, $this->adminB, null, OrganizationRole::Admin);
    }

    /**
     * @return iterable<string, array{0: Permission, 1: bool}>
     */
    public static function permissions(): iterable
    {
        $installationScoped = [
            Permission::SystemConfigure,
            Permission::AuditLogView,
            Permission::AuditLogViewAccess,
            // Grants and revokes installation roles: product decision of #490.
            Permission::RolesManage,
        ];

        foreach (Permission::cases() as $permission) {
            yield $permission->value => [$permission, ! in_array($permission, $installationScoped, true)];
        }
    }

    #[DataProvider('permissions')]
    public function test_an_organization_admin_holds_each_organization_permission_only_in_the_own_organization(Permission $permission, bool $isHeld): void
    {
        $bankOfA = LockerBank::factory()->create(['organization_id' => $this->organizationA->id]);
        $bankOfB = LockerBank::factory()->create(['organization_id' => $this->organizationB->id]);

        $this->assertSame($isHeld, $this->adminB->can($permission->value, $bankOfB));
        $this->assertFalse($this->adminB->can($permission->value, $bankOfA));

        app(OrganizationContext::class)->set($this->organizationB);
        $this->assertSame($isHeld, $this->adminB->can($permission->value));

        app(OrganizationContext::class)->set($this->organizationA);
        $this->assertFalse($this->adminB->can($permission->value));
    }

    public function test_each_record_of_another_organization_returns_not_found(): void
    {
        $compartmentOfA = $this->compartmentIn($this->organizationA);
        $groupOfA = Group::factory()->create(['organization_id' => $this->organizationA->id]);
        $userOfA = User::factory()->create();

        $this->actingAs($this->adminB);

        foreach ([
            CompartmentResource::getUrl('view', ['record' => $compartmentOfA], tenant: $this->organizationB),
            GroupResource::getUrl('edit', ['record' => $groupOfA], tenant: $this->organizationB),
            UserResource::getUrl('edit', ['record' => $userOfA], tenant: $this->organizationB),
        ] as $url) {
            $this->get($url)->assertNotFound();
        }
    }

    public function test_each_screen_of_the_own_organization_opens(): void
    {
        $compartmentOfB = $this->compartmentIn($this->organizationB);
        $groupOfB = Group::factory()->create(['organization_id' => $this->organizationB->id]);
        $userOfB = $this->memberOf($this->organizationB);

        $this->actingAs($this->adminB);

        foreach ([
            CompartmentResource::getUrl('index', tenant: $this->organizationB),
            CompartmentResource::getUrl('view', ['record' => $compartmentOfB], tenant: $this->organizationB),
            GroupResource::getUrl('index', tenant: $this->organizationB),
            GroupResource::getUrl('edit', ['record' => $groupOfB], tenant: $this->organizationB),
            UserResource::getUrl('index', tenant: $this->organizationB),
            UserResource::getUrl('edit', ['record' => $userOfB], tenant: $this->organizationB),
        ] as $url) {
            $this->get($url)->assertOk();
        }
    }

    /**
     * A crafted Livewire request cannot mount a record of another
     * organization either.
     */
    public function test_a_crafted_livewire_request_for_a_user_of_another_organization_is_not_found(): void
    {
        $userOfA = User::factory()->create();
        $this->actingInTenantB();

        Livewire::test(EditUser::class, ['record' => $userOfA->getKey()])
            ->assertNotFound();
    }

    public function test_the_audit_log_stays_closed_to_an_organization_admin(): void
    {
        $this->actingAs($this->adminB)
            ->get(AuditLogResource::getUrl('index', tenant: $this->organizationB))
            ->assertForbidden();
    }

    public function test_an_organization_admin_grants_compartment_access_in_the_own_organization(): void
    {
        $compartmentOfB = $this->compartmentIn($this->organizationB);
        $userOfB = $this->memberOf($this->organizationB);
        $this->actingInTenantB();

        Livewire::test(UserAccessesRelationManager::class, [
            'ownerRecord' => $compartmentOfB,
            'pageClass' => ViewCompartment::class,
        ])
            ->callAction(TestAction::make('grantAccess')->table(), data: ['user_ids' => [(string) $userOfB->id]])
            ->assertHasNoActionErrors();

        $this->assertTrue(app(CompartmentAccessService::class)->hasActiveDirectAccess($userOfB, $compartmentOfB));
    }

    /**
     * The service checks the permission in the organization of the
     * compartment, not only in the tenant.
     */
    public function test_an_organization_admin_cannot_grant_a_compartment_of_another_organization(): void
    {
        $compartmentOfA = $this->compartmentIn($this->organizationA);
        $userOfBoth = $this->memberOf($this->organizationB);
        app(OrganizationMembershipService::class)->addMember($this->organizationA, $userOfBoth);
        app(OrganizationContext::class)->set($this->organizationB);

        $this->expectException(AuthorizationException::class);
        app(CompartmentAccessService::class)->grantAccess($userOfBoth, $compartmentOfA, actor: $this->adminB);
    }

    public function test_an_organization_admin_cannot_change_a_group_of_another_organization(): void
    {
        $groupOfA = Group::factory()->create(['organization_id' => $this->organizationA->id]);
        app(OrganizationContext::class)->set($this->organizationB);

        $this->expectException(AuthorizationException::class);
        app(GroupAccessService::class)->archiveGroup($groupOfA, $this->adminB);
    }

    public function test_an_organization_admin_cannot_change_installation_roles(): void
    {
        $userOfB = $this->memberOf($this->organizationB);
        $this->actingInTenantB();

        Livewire::test(EditUser::class, ['record' => $userOfB->getKey()])
            ->assertActionHidden('changeRole');

        $this->expectException(AuthorizationException::class);
        app(UserAdministrationService::class)->changeRole($this->adminB, $userOfB, Role::PlatformAdmin);
    }

    /**
     * Group membership and direct grants make no exception for an admin
     * account (#254), so the pickers do not offer one, also not an
     * organization admin.
     */
    public function test_the_member_picker_offers_no_organization_admin(): void
    {
        $groupOfB = Group::factory()->create(['organization_id' => $this->organizationB->id]);
        $userOfB = $this->memberOf($this->organizationB);
        $this->actingInTenantB();

        $component = Livewire::test(MembersRelationManager::class, [
            'ownerRecord' => $groupOfB,
            'pageClass' => EditGroup::class,
        ]);
        $options = (new ReflectionMethod(MembersRelationManager::class, 'addableUserOptions'))->invoke($component->instance());

        $this->assertArrayHasKey((string) $userOfB->id, $options);
        $this->assertArrayNotHasKey((string) $this->adminB->id, $options);
    }

    public function test_the_user_list_shows_only_members_of_the_tenant(): void
    {
        $userOfA = User::factory()->create();
        $userOfB = $this->memberOf($this->organizationB);
        $this->actingInTenantB();

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$userOfB])
            ->assertCanNotSeeTableRecords([$userOfA]);
    }

    /**
     * An installation manager keeps the installation permissions, but the
     * list in a tenant URL is scoped like for everyone else.
     */
    public function test_an_installation_manager_sees_only_members_of_the_tenant(): void
    {
        $manager = User::factory()->create();
        $this->grantInstallationRole($manager, Role::Manager);
        $userOfB = $this->memberOf($this->organizationB);
        $userOfA = User::factory()->create();
        $this->actingAs($manager);
        Filament::setTenant($this->organizationA);

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$userOfA])
            ->assertCanNotSeeTableRecords([$userOfB]);
    }

    public function test_an_organization_admin_manages_the_account_of_a_user_of_the_own_organization_only(): void
    {
        $userOfB = $this->memberOf($this->organizationB);
        // The last-admin guard needs an installation admin to remain.
        User::factory()->create()->makeAdmin();
        $this->actingInTenantB();

        $this->assertTrue(UserResource::canEdit($userOfB));
        $this->assertTrue(UserResource::canDelete($userOfB));

        $this->assertTrue(app(UserAdministrationService::class)->deleteUser($this->adminB, $userOfB));
        $this->assertNull(User::query()->find($userOfB->id));
    }

    /**
     * ADR-0067 decision 20: the profile, the password and the deletion of an
     * account reach every organization of the user. An organization admin of
     * B sees a user who is also a member of A, but cannot change the account.
     */
    public function test_an_organization_admin_cannot_change_the_account_of_a_user_who_is_also_in_another_organization(): void
    {
        $userOfBoth = $this->memberOf($this->organizationB);
        app(OrganizationMembershipService::class)->addMember($this->organizationA, $userOfBoth);
        $this->actingInTenantB();

        $this->assertTrue(UserResource::canView($userOfBoth));
        $this->assertFalse(UserResource::canEdit($userOfBoth));
        $this->assertFalse(UserResource::canDelete($userOfBoth));

        Livewire::test(EditUser::class, ['record' => $userOfBoth->getKey()])
            ->assertActionHidden('delete')
            ->assertActionHidden('sendPasswordResetLink')
            ->fillForm(['first_name' => 'Changed'])
            ->call('save')
            ->assertForbidden();

        $this->assertNotSame('Changed', $userOfBoth->fresh()?->first_name);

        Livewire::test(ListUsers::class)
            ->set('selectedTableRecords', [(string) $userOfBoth->id])
            ->callAction(TestAction::make('delete')->table()->bulk());
        $this->assertNotNull(User::query()->find($userOfBoth->id));

        $this->expectException(AuthorizationException::class);
        app(UserAdministrationService::class)->deleteUser($this->adminB, $userOfBoth);
    }

    /**
     * The organization admin of B may still grant access in B to a user who
     * is also a member of A.
     */
    public function test_an_organization_admin_grants_access_in_the_own_organization_to_a_user_of_two_organizations(): void
    {
        $userOfBoth = $this->memberOf($this->organizationB);
        app(OrganizationMembershipService::class)->addMember($this->organizationA, $userOfBoth);
        $compartmentOfB = $this->compartmentIn($this->organizationB);
        $compartmentOfA = $this->compartmentIn($this->organizationA);
        $this->actingInTenantB();

        $component = Livewire::test(CompartmentAccessesRelationManager::class, [
            'ownerRecord' => $userOfBoth,
            'pageClass' => EditUser::class,
        ]);
        $options = (new ReflectionMethod(CompartmentAccessesRelationManager::class, 'grantableCompartmentOptions'))->invoke($component->instance());

        $this->assertSame([(string) $compartmentOfB->id], array_keys($options));

        $component
            ->callAction(TestAction::make('grantAccess')->table(), data: ['compartment_ids' => [(string) $compartmentOfB->id]])
            ->assertHasNoActionErrors();
        $this->assertTrue(app(CompartmentAccessService::class)->hasActiveDirectAccess($userOfBoth, $compartmentOfB));

        // A crafted request with a compartment of A grants nothing.
        $component
            ->callAction(TestAction::make('grantAccess')->table(), data: ['compartment_ids' => [(string) $compartmentOfA->id]]);
        $this->assertFalse(app(CompartmentAccessService::class)->hasActiveDirectAccess($userOfBoth, $compartmentOfA));
    }

    /**
     * The relation managers of a user show only the grants and groups of the
     * tenant.
     */
    public function test_the_relation_managers_of_a_user_show_only_data_of_the_tenant(): void
    {
        $userOfBoth = $this->userOfBothWithGrants();
        $this->actingInTenantB();

        Livewire::test(GroupMembershipsRelationManager::class, ['ownerRecord' => $userOfBoth, 'pageClass' => EditUser::class])
            ->assertCanSeeTableRecords([Group::query()->where('name', 'Team B')->sole()])
            ->assertCanNotSeeTableRecords([Group::query()->where('name', 'Team A')->sole()]);

        Livewire::test(CompartmentAccessesRelationManager::class, ['ownerRecord' => $userOfBoth, 'pageClass' => EditUser::class])
            ->assertCanSeeTableRecords([$this->grantOf($userOfBoth, $this->organizationB)])
            ->assertCanNotSeeTableRecords([$this->grantOf($userOfBoth, $this->organizationA)]);
    }

    /**
     * A crafted Livewire request for a grant of another organization finds
     * no record, so it revokes nothing.
     */
    public function test_a_crafted_revoke_of_a_grant_of_another_organization_revokes_nothing(): void
    {
        $userOfBoth = $this->userOfBothWithGrants();
        $grantOfA = $this->grantOf($userOfBoth, $this->organizationA);
        $this->actingInTenantB();

        try {
            Livewire::test(CompartmentAccessesRelationManager::class, ['ownerRecord' => $userOfBoth, 'pageClass' => EditUser::class])
                ->callAction(TestAction::make('revokeAccess')->table($grantOfA));
        } catch (\Throwable) {
            // Filament may refuse the unknown record outright.
        }

        $this->assertNull($grantOfA->fresh()?->revoked_at);
    }

    /**
     * A user of A and B with a direct grant and a group in each organization.
     */
    private function userOfBothWithGrants(): User
    {
        $userOfBoth = $this->memberOf($this->organizationB);
        app(OrganizationMembershipService::class)->addMember($this->organizationA, $userOfBoth);
        $installationAdmin = User::factory()->create();
        $installationAdmin->makeAdmin();

        foreach (['A' => $this->organizationA, 'B' => $this->organizationB] as $name => $organization) {
            app(CompartmentAccessService::class)->grantAccess($userOfBoth, $this->compartmentIn($organization), actor: $installationAdmin);
            $group = app(GroupAccessService::class)->createGroup('Team '.$name, actor: $installationAdmin, organization: $organization);
            app(GroupAccessService::class)->addUser($group, $userOfBoth, actor: $installationAdmin);
        }

        return $userOfBoth;
    }

    private function grantOf(User $user, Organization $organization): CompartmentAccess
    {
        return CompartmentAccess::query()
            ->where('user_id', $user->id)
            ->where('organization_id', $organization->id)
            ->sole();
    }

    /**
     * Review finding B1: an installation role holds rights in every
     * organization. An organization admin must not take over such an
     * account, also when the user is a member of the own organization only.
     */
    public function test_an_organization_admin_cannot_change_the_account_of_an_installation_manager(): void
    {
        $managerOfB = $this->memberOf($this->organizationB);
        $this->grantInstallationRole($managerOfB, Role::Manager);
        $service = app(UserAdministrationService::class);
        $this->actingInTenantB();

        $this->assertTrue(UserResource::canView($managerOfB));
        $this->assertFalse(UserResource::canEdit($managerOfB));
        $this->assertFalse(UserResource::canDelete($managerOfB));
        $this->assertFalse($service->canManageUser($this->adminB, $managerOfB));

        Livewire::test(EditUser::class, ['record' => $managerOfB->getKey()])
            ->assertActionHidden('delete')
            ->assertActionHidden('sendPasswordResetLink')
            ->assertActionHidden('sendVerificationEmail')
            ->fillForm(['email' => 'taken-over@example.test'])
            ->call('save')
            ->assertForbidden();

        foreach ([
            fn () => $service->deleteUser($this->adminB, $managerOfB),
            fn () => $service->sendPasswordResetLink($this->adminB, $managerOfB),
            fn () => $service->sendVerificationEmail($this->adminB, $managerOfB),
        ] as $action) {
            $this->assertThrows($action, AuthorizationException::class);
        }

        $this->assertNotSame('taken-over@example.test', $managerOfB->fresh()?->email);
        $this->assertNotNull(User::query()->find($managerOfB->id));
    }

    /**
     * Review finding H1: an admin who changes the email of a user must not
     * keep the old verification. Otherwise the admin of B could set the email
     * of a verified account to an address in A. When A then adds that email,
     * the account joins A (decision 20), and A's grant opens the compartment.
     */
    public function test_an_email_changed_by_an_admin_must_be_verified_again_before_the_account_opens_anything(): void
    {
        NotificationFacade::fake();
        $installationAdmin = User::factory()->create();
        $installationAdmin->makeAdmin();
        $this->actingInTenantB();
        Livewire::test(CreateUser::class)
            ->fillForm(['first_name' => 'Mallory', 'last_name' => 'Owned', 'email' => 'mallory@b.example'])
            ->call('create')
            ->assertHasNoFormErrors();
        $account = User::query()->where('email', 'mallory@b.example')->sole();
        $account->markEmailAsVerified();

        Livewire::test(EditUser::class, ['record' => $account->getKey()])
            ->fillForm(['email' => 'victim@a.example'])
            ->call('save')
            ->assertHasNoFormErrors();

        $account->refresh();
        $this->assertSame('victim@a.example', $account->email);
        $this->assertNull($account->email_verified_at);
        NotificationFacade::assertSentTo($account, WebVerifyEmailNotification::class);

        app(OrganizationContext::class)->set($this->organizationA);
        $joined = app(UserAdministrationService::class)->createMember([
            'email' => 'victim@a.example',
            'first_name' => 'Victim',
            'last_name' => 'A',
            'password' => 'irrelevant-password',
        ], $installationAdmin->id);
        $this->assertTrue($joined->is($account));
        $compartmentOfA = $this->compartmentIn($this->organizationA);
        app(CompartmentAccessService::class)->grantAccess($joined, $compartmentOfA, actor: $installationAdmin);

        $result = app(CompartmentAccessService::class)->requestOpen($joined->fresh() ?? $joined, $compartmentOfA, requireAcceptedTerms: false);

        $this->assertFalse($result['authorized']);
        $this->assertSame('unverified_email', $result['reason']);
    }

    /**
     * Review finding L4: the warning reads only compartments of the tenant.
     */
    public function test_the_other_groups_warning_ignores_compartments_of_another_organization(): void
    {
        $installationAdmin = User::factory()->create();
        $installationAdmin->makeAdmin();
        $compartmentOfA = $this->compartmentIn($this->organizationA);
        $groupOfA = app(GroupAccessService::class)->createGroup('Team A', actor: $installationAdmin, organization: $this->organizationA);
        app(GroupAccessService::class)->grantCompartmentAccess($groupOfA, $compartmentOfA, actor: $installationAdmin);
        $this->actingInTenantB();

        $this->assertNull(AccessPickerOptions::otherGroupsWarning([(string) $compartmentOfA->id]));
    }

    /**
     * Review round 2: the membership cache of a user instance follows a new
     * membership in the same request.
     */
    public function test_a_new_membership_clears_the_membership_cache_of_the_user(): void
    {
        $user = User::factory()->withoutOrganization()->create();
        $this->assertSame([], $user->administeredOrganizationIds());
        $user->load('organizations');

        app(OrganizationMembershipService::class)->addMember($this->organizationB, $user, null, OrganizationRole::Admin);

        $this->assertSame([$this->organizationB->id], $user->administeredOrganizationIds());
        $this->assertSame([$this->organizationB->id], $user->organizationIds());
    }

    /**
     * Review round 2: one rule for installation roles. An organization admin
     * does not grant access to a user with an installation role, directly or
     * through a group. The pickers do not offer such a user.
     */
    public function test_an_organization_admin_cannot_grant_access_to_an_installation_manager(): void
    {
        $managerOfB = $this->memberOf($this->organizationB);
        $this->grantInstallationRole($managerOfB, Role::Manager);
        $userOfB = $this->memberOf($this->organizationB);
        $compartmentOfB = $this->compartmentIn($this->organizationB);
        $groupOfB = Group::factory()->create(['organization_id' => $this->organizationB->id]);
        $this->actingInTenantB();

        $userOptions = (new ReflectionMethod(UserAccessesRelationManager::class, 'grantableUserOptions'))->invoke(
            Livewire::test(UserAccessesRelationManager::class, ['ownerRecord' => $compartmentOfB, 'pageClass' => ViewCompartment::class])->instance(),
        );
        $memberOptions = (new ReflectionMethod(MembersRelationManager::class, 'addableUserOptions'))->invoke(
            Livewire::test(MembersRelationManager::class, ['ownerRecord' => $groupOfB, 'pageClass' => EditGroup::class])->instance(),
        );

        foreach ([$userOptions, $memberOptions] as $options) {
            $this->assertArrayHasKey((string) $userOfB->id, $options);
            $this->assertArrayNotHasKey((string) $managerOfB->id, $options);
        }

        $this->assertThrows(
            fn () => app(CompartmentAccessService::class)->grantAccess($managerOfB, $compartmentOfB, actor: $this->adminB),
            AuthorizationException::class,
        );
        $this->assertThrows(
            fn () => app(GroupAccessService::class)->addUser($groupOfB, $managerOfB, actor: $this->adminB),
            AuthorizationException::class,
        );
    }

    public function test_an_installation_admin_still_grants_access_to_an_installation_manager(): void
    {
        $managerOfB = $this->memberOf($this->organizationB);
        $this->grantInstallationRole($managerOfB, Role::Manager);
        $compartmentOfB = $this->compartmentIn($this->organizationB);
        $installationAdmin = User::factory()->create();
        $installationAdmin->makeAdmin();

        app(CompartmentAccessService::class)->grantAccess($managerOfB, $compartmentOfB, actor: $installationAdmin);

        $this->assertTrue(app(CompartmentAccessService::class)->hasActiveDirectAccess($managerOfB, $compartmentOfB));
    }

    /**
     * Self-review M1: opening and the compartment note check the permission
     * in the organization of the compartment, not in the panel context.
     */
    public function test_an_organization_admin_opens_and_notes_only_compartments_of_the_own_organization(): void
    {
        MQTT::shouldReceive('connection')->andReturn(new FakeMqttClient);
        $compartmentOfA = $this->compartmentIn($this->organizationA);
        $compartmentOfB = $this->compartmentIn($this->organizationB);
        app(OrganizationContext::class)->set($this->organizationB);
        $access = app(CompartmentAccessService::class);

        $this->assertTrue($access->requestOpen($this->adminB, $compartmentOfB, requireAcceptedTerms: false)['authorized']);
        $this->assertSame('missing_active_access', $access->requestOpen($this->adminB, $compartmentOfA, requireAcceptedTerms: false)['reason']);

        app(CompartmentService::class)->updateContentNote($this->adminB, $compartmentOfB, 'Tools');
        $this->assertSame('Tools', $compartmentOfB->fresh()?->content_note);
        $this->assertThrows(
            fn () => app(CompartmentService::class)->updateContentNote($this->adminB, $compartmentOfA, 'Tools'),
            AuthorizationException::class,
        );
    }

    /**
     * A revoke reduces access, so an organization admin may
     * revoke the grant of an installation manager in the own organization.
     * A grant stays refused.
     */
    public function test_an_organization_admin_revokes_but_does_not_grant_access_of_an_installation_manager(): void
    {
        $managerOfB = $this->memberOf($this->organizationB);
        $this->grantInstallationRole($managerOfB, Role::Manager);
        $compartmentOfB = $this->compartmentIn($this->organizationB);
        $otherCompartmentOfB = $this->compartmentIn($this->organizationB);
        $installationAdmin = User::factory()->create();
        $installationAdmin->makeAdmin();
        $access = app(CompartmentAccessService::class);
        $access->grantAccess($managerOfB, $compartmentOfB, actor: $installationAdmin);
        app(OrganizationContext::class)->set($this->organizationB);

        $access->revokeAccess($managerOfB, $compartmentOfB, $this->adminB);
        $this->assertFalse($access->hasActiveDirectAccess($managerOfB, $compartmentOfB));

        $this->expectException(AuthorizationException::class);
        $access->grantAccess($managerOfB, $otherCompartmentOfB, actor: $this->adminB);
    }

    /**
     * An old stored role row `user` is no installation role.
     * It neither lets an organization admin pass the rule, nor blocks a plain
     * user for an organization admin.
     */
    public function test_a_stored_user_role_row_is_no_installation_role(): void
    {
        $plainUser = $this->memberOf($this->organizationB);
        UserRole::query()->create(['user_id' => $plainUser->id, 'role' => Role::User->value, 'granted_at' => now()]);
        $managerOfB = $this->memberOf($this->organizationB);
        $this->grantInstallationRole($managerOfB, Role::Manager);
        UserRole::query()->create(['user_id' => $this->adminB->id, 'role' => Role::User->value, 'granted_at' => now()]);
        $this->adminB->flushPermissionCache();
        $this->adminB->unsetRelation('userRoles');
        $groupOfB = Group::factory()->create(['organization_id' => $this->organizationB->id]);
        $this->actingInTenantB();

        $this->assertFalse($plainUser->fresh()?->hasInstallationRole());
        $this->assertTrue(app(UserAdministrationService::class)->canManageAccount($this->adminB, $plainUser));
        $this->assertFalse(app(UserAdministrationService::class)->canManageUser($this->adminB, $managerOfB));

        $options = (new ReflectionMethod(MembersRelationManager::class, 'addableUserOptions'))->invoke(
            Livewire::test(MembersRelationManager::class, ['ownerRecord' => $groupOfB, 'pageClass' => EditGroup::class])->instance(),
        );
        $this->assertArrayHasKey((string) $plainUser->id, $options);
        $this->assertArrayNotHasKey((string) $managerOfB->id, $options);
    }

    /**
     * The user page follows the same rule as the service: Revoke is shown for
     * the grant of an installation manager, Grant is not.
     */
    public function test_the_user_page_offers_revoke_but_not_grant_for_an_installation_manager(): void
    {
        $managerOfB = $this->memberOf($this->organizationB);
        $this->grantInstallationRole($managerOfB, Role::Manager);
        $compartmentOfB = $this->compartmentIn($this->organizationB);
        $installationAdmin = User::factory()->create();
        $installationAdmin->makeAdmin();
        app(CompartmentAccessService::class)->grantAccess($managerOfB, $compartmentOfB, actor: $installationAdmin);
        $grant = $this->grantOf($managerOfB, $this->organizationB);
        $this->actingInTenantB();

        Livewire::test(CompartmentAccessesRelationManager::class, ['ownerRecord' => $managerOfB, 'pageClass' => EditUser::class])
            ->assertActionHidden(TestAction::make('grantAccess')->table())
            ->assertActionVisible(TestAction::make('revokeAccess')->table($grant))
            ->callAction(TestAction::make('revokeAccess')->table($grant));

        $this->assertFalse(app(CompartmentAccessService::class)->hasActiveDirectAccess($managerOfB, $compartmentOfB));
    }

    /**
     * ADR-0067 decision 13: an installation admin may delete the last admin of
     * an organization, but the confirmation names the organization.
     */
    public function test_deleting_the_last_org_admin_warns_with_the_organization_name(): void
    {
        $this->actingAsInstallationAdminInTenantB();
        $warning = trans_choice('{1} :organizations will have no organization admin after this.|[2,*] :organizations will have no organization admin after this.', 1, ['organizations' => 'Stadtwerke']);

        Livewire::test(EditUser::class, ['record' => $this->adminB->getKey()])
            ->mountAction('delete')
            ->assertMountedActionModalSee($warning);

        Livewire::test(ListUsers::class)
            ->selectTableRecords([$this->adminB->getKey()])
            ->mountAction(TestAction::make('delete')->table()->bulk())
            ->assertMountedActionModalSee($warning);

        // The plural form names each organization.
        // The only admin of A, a plain member of B, so the table of B lists it.
        $adminOfA = User::factory()->withoutOrganization()->create();
        app(OrganizationMembershipService::class)->addMember($this->organizationA, $adminOfA, null, OrganizationRole::Admin);
        app(OrganizationMembershipService::class)->addMember($this->organizationB, $adminOfA);
        $names = collect([$this->organizationA->name, $this->organizationB->name])->sort()->implode(', ');

        Livewire::test(ListUsers::class)
            ->selectTableRecords([$adminOfA->getKey(), $this->adminB->getKey()])
            ->mountAction(TestAction::make('delete')->table()->bulk())
            ->assertMountedActionModalSee(trans_choice('{1} :organizations will have no organization admin after this.|[2,*] :organizations will have no organization admin after this.', 2, ['organizations' => $names]));
    }

    public function test_deleting_an_org_admin_does_not_warn_when_another_admin_stays(): void
    {
        $otherAdminOfB = User::factory()->withoutOrganization()->create();
        app(OrganizationMembershipService::class)->addMember($this->organizationB, $otherAdminOfB, null, OrganizationRole::Admin);
        $this->actingAsInstallationAdminInTenantB();
        $warning = trans_choice('{1} :organizations will have no organization admin after this.|[2,*] :organizations will have no organization admin after this.', 1, ['organizations' => 'Stadtwerke']);

        Livewire::test(EditUser::class, ['record' => $this->adminB->getKey()])
            ->mountAction('delete')
            ->assertMountedActionModalSee(__('filament-actions::modal.confirmation'))
            ->assertMountedActionModalDontSee($warning);

        Livewire::test(ListUsers::class)
            ->selectTableRecords([$this->adminB->getKey()])
            ->mountAction(TestAction::make('delete')->table()->bulk())
            ->assertMountedActionModalSee(__('filament-actions::modal.confirmation'))
            ->assertMountedActionModalDontSee($warning);

        // Both admins in one selection leave B without an admin.
        Livewire::test(ListUsers::class)
            ->selectTableRecords([$this->adminB->getKey(), $otherAdminOfB->getKey()])
            ->mountAction(TestAction::make('delete')->table()->bulk())
            ->assertMountedActionModalSee($warning);
    }

    /**
     * ADR-0067 decision 17: the warning must not show an organization that
     * the actor may not see. The service refuses the deletion anyway.
     */
    public function test_the_delete_warning_hides_organizations_from_an_org_admin(): void
    {
        $secret = Organization::query()->create(['name' => 'SecretOrgXYZ', 'slug' => 'secret-org']);
        $adminOfSecret = User::factory()->withoutOrganization()->create();
        app(OrganizationMembershipService::class)->addMember($secret, $adminOfSecret, null, OrganizationRole::Admin);
        app(OrganizationMembershipService::class)->addMember($this->organizationB, $adminOfSecret);
        $this->actingInTenantB();

        Livewire::test(ListUsers::class)
            ->selectTableRecords([$adminOfSecret->getKey()])
            ->mountAction(TestAction::make('delete')->table()->bulk())
            ->assertMountedActionModalSee(__('filament-actions::modal.confirmation'))
            ->assertMountedActionModalDontSee('SecretOrgXYZ');
    }

    /**
     * The Roles column shows the role in the current organization. It does
     * not show the role in another organization (ADR-0067 decision 17).
     */
    public function test_the_roles_column_shows_the_organization_admin_of_the_current_tenant_only(): void
    {
        $adminOfAMemberOfB = User::factory()->withoutOrganization()->create();
        app(OrganizationMembershipService::class)->addMember($this->organizationA, $adminOfAMemberOfB, null, OrganizationRole::Admin);
        app(OrganizationMembershipService::class)->addMember($this->organizationB, $adminOfAMemberOfB);
        $this->actingAs($this->adminB);
        Filament::setTenant($this->organizationB);

        Livewire::test(ListUsers::class)
            ->assertTableColumnStateSet('roles', [__('Organization admin')], record: $this->adminB)
            ->assertTableColumnStateSet('roles', [__('User')], record: $adminOfAMemberOfB);

        Filament::setTenant($this->organizationA);
        $this->assertSame([__('Organization admin')], UserResource::roleLabels($adminOfAMemberOfB));
    }

    private function actingAsInstallationAdminInTenantB(): void
    {
        $installationAdmin = User::factory()->withoutOrganization()->create();
        $installationAdmin->makeAdmin();
        $this->actingAs($installationAdmin);
        Filament::setTenant($this->organizationB);
    }

    /**
     * An organization admin changes the own email on the panel profile page
     * (ADR-0067 decision 20). The new address needs a new verification.
     */
    public function test_an_email_changed_on_the_profile_page_must_be_verified_again(): void
    {
        NotificationFacade::fake();
        $this->assertNotNull($this->adminB->email_verified_at);
        $this->actingInTenantB();

        Livewire::test(EditProfile::class)
            ->fillForm(['email' => 'new-admin-b@example.test', 'currentPassword' => 'password'])
            ->call('save')
            ->assertHasNoFormErrors();

        $admin = $this->adminB->fresh();
        $this->assertSame('new-admin-b@example.test', $admin?->email);
        $this->assertNull($admin?->email_verified_at);
        NotificationFacade::assertSentTo($admin, VerifyEmail::class);
    }

    private function actingInTenantB(): void
    {
        $this->actingAs($this->adminB);
        Filament::setTenant($this->organizationB);
    }

    private function grantInstallationRole(User $user, Role $role): void
    {
        $actor = User::factory()->create();
        $actor->makeAdmin();
        app(UserAdministrationService::class)->changeRole($actor, $user, $role);
    }

    private function compartmentIn(Organization $organization): Compartment
    {
        return Compartment::factory()
            ->for(LockerBank::factory()->create(['organization_id' => $organization->id]))
            ->create();
    }

    private function memberOf(Organization $organization): User
    {
        $user = User::factory()->withoutOrganization()->create();
        app(OrganizationMembershipService::class)->addMember($organization, $user);

        return $user;
    }
}
