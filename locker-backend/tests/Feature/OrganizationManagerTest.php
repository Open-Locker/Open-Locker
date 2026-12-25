<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Aggregates\UserRoleAggregate;
use App\Enums\OrganizationRole;
use App\Enums\Permission;
use App\Enums\Role;
use App\Filament\Resources\AuditLogResource;
use App\Filament\Resources\AuditLogResource\Pages\ListAuditLog;
use App\Filament\Resources\CompartmentResource;
use App\Filament\Resources\CompartmentResource\Pages\ViewCompartment;
use App\Filament\Resources\CompartmentResource\Widgets\CompartmentAuditHistory;
use App\Filament\Resources\GroupResource;
use App\Filament\Resources\PrivacyPolicyVersionResource;
use App\Filament\Resources\PrivacyPolicyVersionResource\Pages\ListPrivacyPolicyVersions;
use App\Filament\Resources\TermsDocumentVersionResource;
use App\Filament\Resources\TermsDocumentVersionResource\Pages\ListTermsDocumentVersions;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Models\AuditEvent;
use App\Models\Compartment;
use App\Models\Group;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Mqtt\Publishers\OpenCompartmentCommandPublisher;
use App\Services\CompartmentAccessService;
use App\Services\OrganizationMembershipService;
use App\Services\UserAdministrationService;
use App\StorableEvents\CompartmentAccessGranted;
use App\StorableEvents\CompartmentContentNoteUpdated;
use App\StorableEvents\CompartmentOpened;
use App\StorableEvents\LockerWasProvisioned;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PhpMqtt\Client\Facades\MQTT;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\Fakes\FakeMqttClient;
use Tests\Support\MakesManagers;
use Tests\Support\RevokesPlatformAdmin;
use Tests\TestCase;

/**
 * #491: a manager works only in the organizations where they have the role.
 * There, they see the history per compartment. The terms, the privacy policy
 * and the audit log stay with the platform admins, also with one organization.
 *
 * OrganizationAuthorizationMatrixTest covers the user accounts, and
 * TenantActionCrawlTest tries every page and action with records of another
 * organization.
 */
class OrganizationManagerTest extends TestCase
{
    use MakesManagers;
    use RefreshDatabase;
    use RevokesPlatformAdmin;

    private Organization $organizationA;

    private User $manager;

    private Compartment $compartmentOfA;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->organizationA = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
        $this->manager = $this->makeManagerOf($this->organizationA);
        $this->compartmentOfA = $this->compartmentIn($this->organizationA);
    }

    /**
     * @return iterable<string, array{0: bool}>
     */
    public static function modes(): iterable
    {
        yield 'multi-organization mode on' => [true];
        yield 'multi-organization mode off' => [false];
    }

    #[DataProvider('modes')]
    public function test_a_manager_works_in_the_own_organization_without_the_installation_screens(bool $multiOrganization): void
    {
        config()->set('organizations.multi_organization', $multiOrganization);
        $this->actingInA($this->manager);

        foreach ([
            UserResource::getUrl('index'),
            UserResource::getUrl('create'),
            GroupResource::getUrl('index'),
            CompartmentResource::getUrl('index'),
            CompartmentResource::getUrl('view', ['record' => $this->compartmentOfA]),
        ] as $url) {
            $this->get($url)->assertOk()
                ->assertDontSee(TermsDocumentVersionResource::getUrl('index'))
                ->assertDontSee(PrivacyPolicyVersionResource::getUrl('index'))
                ->assertDontSee(AuditLogResource::getUrl('index'));
        }

        foreach ([TermsDocumentVersionResource::class, PrivacyPolicyVersionResource::class, AuditLogResource::class] as $resource) {
            $this->get($resource::getUrl('index'))->assertForbidden();
        }
        foreach ([ListTermsDocumentVersions::class, ListPrivacyPolicyVersions::class, ListAuditLog::class] as $page) {
            Livewire::test($page)->assertForbidden();
        }
    }

    #[DataProvider('modes')]
    public function test_a_manager_sees_the_openings_and_access_changes_of_a_compartment(bool $multiOrganization): void
    {
        config()->set('organizations.multi_organization', $multiOrganization);
        $this->actingInA($this->manager);
        $member = User::factory()->create();
        app(CompartmentAccessService::class)->grantAccess($member, $this->compartmentOfA, actor: $this->manager);
        event(new CompartmentOpened(
            lockerBankUuid: (string) $this->compartmentOfA->locker_bank_id,
            compartmentUuid: (string) $this->compartmentOfA->getKey(),
            compartmentNumber: $this->compartmentOfA->number,
            transactionId: (string) Str::uuid(),
        ));
        $granted = AuditEvent::query()->where('event_class', CompartmentAccessGranted::class)->sole();
        $opened = AuditEvent::query()->where('event_class', CompartmentOpened::class)->sole();

        // No event outside the access category names a compartment today. A
        // later one must stay hidden from a manager.
        $configured = $granted->replicate()->forceFill([
            'aggregate_uuid' => (string) Str::uuid(),
            'event_class' => LockerWasProvisioned::class,
            'created_at' => now(),
        ]);
        $configured->save();

        Livewire::test(ViewCompartment::class, ['record' => $this->compartmentOfA->getKey()])
            ->assertSeeLivewire(CompartmentAuditHistory::class);
        Livewire::test(CompartmentAuditHistory::class, ['record' => $this->compartmentOfA])
            ->assertCanSeeTableRecords([$granted, $opened])
            ->assertCanNotSeeTableRecords([$configured]);
    }

    /**
     * An organization admin holds every right of a manager.
     */
    public function test_an_organization_admin_sees_the_history_too(): void
    {
        $admin = User::factory()->create();
        app(OrganizationMembershipService::class)->changeRole($this->organizationA, $admin, OrganizationRole::Admin);
        $this->actingInA($admin);

        Livewire::test(CompartmentAuditHistory::class, ['record' => $this->compartmentOfA])->assertOk();
    }

    /**
     * ADR-0067 decision 20. With the mode on, OrganizationAuthorizationMatrixTest
     * shows that only a platform admin deletes accounts.
     */
    public function test_with_one_organization_a_manager_and_an_admin_delete_accounts_but_no_admin(): void
    {
        config()->set('organizations.multi_organization', false);
        $admin = User::factory()->create();
        $otherAdmin = User::factory()->create();
        $platformAdmin = $this->platformAdmin();
        foreach ([$admin, $otherAdmin] as $user) {
            app(OrganizationMembershipService::class)->changeRole($this->organizationA, $user, OrganizationRole::Admin);
        }

        foreach ([$this->manager, $admin] as $actor) {
            $this->actingInA($actor);
            $member = User::factory()->create();

            Livewire::test(EditUser::class, ['record' => $member->getKey()])->callAction('delete');
            $this->assertModelMissing($member);

            foreach ([$otherAdmin, $platformAdmin] as $protected) {
                Livewire::test(EditUser::class, ['record' => $protected->getKey()])->assertActionHidden('delete');
                $this->assertThrows(
                    fn () => app(UserAdministrationService::class)->deleteUser($actor, $protected),
                    AuthorizationException::class,
                );
            }
        }
    }

    public function test_the_history_of_a_compartment_needs_a_role_in_its_organization(): void
    {
        $compartmentOfB = $this->compartmentIn($this->organizationB());

        // The panel acts in A, but the compartment is one of B.
        $this->actingInA($this->manager);
        Livewire::test(CompartmentAuditHistory::class, ['record' => $compartmentOfB])->assertForbidden();
        Livewire::test(CompartmentAuditHistory::class)->assertForbidden();

        $this->actingInA(User::factory()->create());
        Livewire::test(CompartmentAuditHistory::class, ['record' => $this->compartmentOfA])->assertForbidden();
    }

    /**
     * An open page stops to answer when the role is gone.
     */
    public function test_an_open_history_closes_with_the_manager_role(): void
    {
        $this->actingInA($this->manager);
        $history = Livewire::test(CompartmentAuditHistory::class, ['record' => $this->compartmentOfA])->assertOk();

        app(OrganizationMembershipService::class)->changeRole($this->organizationA, $this->manager, OrganizationRole::Member);
        $this->actingAs($this->manager->refresh());

        $history->call('$refresh')->assertForbidden();
    }

    public function test_a_manager_of_a_has_no_right_in_b_also_as_a_member(): void
    {
        $organizationB = $this->organizationB();
        app(OrganizationMembershipService::class)->addMember($organizationB, $this->manager);
        $compartmentOfB = $this->compartmentIn($organizationB);
        $groupOfB = Group::factory()->create(['organization_id' => $organizationB->id]);

        foreach (Permission::cases() as $permission) {
            $this->assertFalse($this->manager->can($permission->value, $organizationB), $permission->value);
            $this->assertFalse($this->manager->can($permission->value, $compartmentOfB), $permission->value);
            $this->assertFalse($this->manager->can($permission->value, $groupOfB), $permission->value);
        }

        $this->assertSame([$this->organizationA->id], $this->manager->getTenants(Filament::getPanel('admin'))->modelKeys());
        $this->actingAs($this->manager);
        $this->get(UserResource::getUrl('index', tenant: $organizationB))->assertNotFound();
        $this->get(CompartmentResource::getUrl('view', ['record' => $compartmentOfB], tenant: $organizationB))->assertNotFound();
        $this->get(CompartmentResource::getUrl('view', ['record' => $compartmentOfB], tenant: $this->organizationA))->assertNotFound();
    }

    /**
     * The app list and the actions agree in B: only the own access counts.
     * In A, a manager opens every compartment, but the list keeps showing
     * only the ones with their own access.
     */
    public function test_the_app_gives_a_manager_of_a_only_granted_compartments_in_b(): void
    {
        MQTT::shouldReceive('connection')->andReturn(new FakeMqttClient);
        $this->mock(OpenCompartmentCommandPublisher::class, function ($mock): void {
            $mock->shouldReceive('publish')->twice();
        });
        $organizationB = $this->organizationB();
        app(OrganizationMembershipService::class)->addMember($organizationB, $this->manager);
        [$granted, $other] = [$this->compartmentIn($organizationB), $this->compartmentIn($organizationB)];
        app(CompartmentAccessService::class)->grantAccess($this->manager, $granted, actor: $this->platformAdmin());
        Sanctum::actingAs($this->manager);

        $listed = collect($this->getJson(route('compartments.accessible'))->assertOk()->json('locker_banks'))
            ->flatMap(fn (array $bank): array => array_column($bank['compartments'], 'id'))
            ->all();
        $this->assertSame([(string) $granted->id], $listed);

        foreach ([[$this->compartmentOfA, true], [$granted, true], [$other, false]] as [$compartment, $isAllowed]) {
            $this->postJson(route('compartments.open', $compartment->id))->assertStatus($isAllowed ? 202 : 403);
            $this->putJson(route('compartments.content-note.update', $compartment->id), ['note' => 'Tools'])->assertStatus($isAllowed ? 200 : 403);
            $this->postJson(route('compartments.help-requests.store', $compartment->id), ['message' => 'Stuck'])->assertStatus($isAllowed ? 202 : 403);
        }

        $this->assertSame(1, EloquentStoredEvent::query()->where('event_class', CompartmentContentNoteUpdated::class)
            ->where('event_properties->compartmentUuid', (string) $this->compartmentOfA->id)->count());
    }

    /**
     * No manager may keep a role that gives access everywhere.
     */
    #[DataProvider('modes')]
    public function test_the_deprecated_global_role_gives_no_right(bool $multiOrganization): void
    {
        config()->set('organizations.multi_organization', $multiOrganization);
        $user = User::factory()->create();
        $this->grantDeprecatedRole($user);

        foreach (Permission::cases() as $permission) {
            $this->assertFalse($user->can($permission->value, $this->organizationA), $permission->value);
        }
        $this->assertFalse($user->canAccessPanel(Filament::getPanel('admin')));
        $this->assertSame([__('User')], UserResource::roleLabels($user));
    }

    /**
     * Otherwise a rollback, or the upgrade command after it, gives the role
     * back to a person who lost it.
     */
    public function test_each_loss_of_the_manager_role_also_removes_the_deprecated_row(): void
    {
        $admin = $this->platformAdmin();
        $administration = app(UserAdministrationService::class);
        $losses = [
            'mode off, change role' => [false, fn (User $user) => $administration->changeRole($admin, $user, Role::User)],
            'mode off, promotion' => [false, fn (User $user) => $administration->changeRole($admin, $user, Role::PlatformAdmin)],
            'mode on, take the role' => [true, fn (User $user) => $administration->changeOrganizationRole($admin, $user, $this->organizationA, OrganizationRole::Member)],
            'mode on, organization admin' => [true, fn (User $user) => $administration->changeOrganizationRole($admin, $user, $this->organizationA, OrganizationRole::Admin)],
            'mode on, removal' => [true, fn (User $user) => $administration->removeMembers($admin, $this->organizationA, [$user])],
        ];

        foreach ($losses as $name => [$multiOrganization, $lose]) {
            config()->set('organizations.multi_organization', $multiOrganization);
            $upgraded = $this->makeManagerOf($this->organizationA);
            $this->grantDeprecatedRole($upgraded);
            $lose($upgraded);
            $this->assertNotContains(Role::LEGACY_MANAGER, $upgraded->fresh()?->roleNames(), $name);
        }

        $events = EloquentStoredEvent::query()->count();
        $this->artisan('platform-admins:upgrade')->assertSuccessful();
        $this->assertSame($events, EloquentStoredEvent::query()->count());
    }

    public function test_a_change_that_keeps_the_manager_role_keeps_the_deprecated_row_for_a_rollback(): void
    {
        $admin = $this->platformAdmin();
        $administration = app(UserAdministrationService::class);
        $this->grantDeprecatedRole($this->manager);

        $administration->changeRole($admin, $this->manager, Role::User, OrganizationRole::Manager);
        config()->set('organizations.multi_organization', true);
        $administration->changeRole($admin, $this->manager, Role::User);
        $organizationB = $this->organizationB();
        $this->makeManagerOf($organizationB, $this->manager);
        $administration->changeOrganizationRole($admin, $this->manager, $organizationB, OrganizationRole::Member);

        $this->assertSame([Role::LEGACY_MANAGER], $this->manager->fresh()?->roleNames());
        $this->assertTrue($this->manager->fresh()?->isManagerOfOrganization($this->organizationA->id));
    }

    /**
     * The migration, and the command that repeats it after a rollback.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function upgrades(): iterable
    {
        yield 'migration' => ['migration'];
        yield 'command after a rollback' => ['command'];
    }

    #[DataProvider('upgrades')]
    public function test_the_upgrade_makes_each_global_manager_a_manager_of_the_default_organization(string $upgrade): void
    {
        $organizationB = $this->organizationB();
        $member = User::factory()->create();
        $onlyInB = User::factory()->withoutOrganization()->create();
        app(OrganizationMembershipService::class)->addMember($organizationB, $onlyInB);
        $organizationAdmin = User::factory()->create();
        app(OrganizationMembershipService::class)->changeRole($this->organizationA, $organizationAdmin, OrganizationRole::Admin);
        $platformAdmin = $this->platformAdmin();
        app(OrganizationMembershipService::class)->changeRole($this->organizationA, $platformAdmin, OrganizationRole::Admin);
        $plainUser = User::factory()->create();
        foreach ([$member, $onlyInB, $organizationAdmin, $platformAdmin] as $manager) {
            $this->grantDeprecatedRole($manager);
        }

        $this->upgrade($upgrade);

        $this->assertSame('manager', $this->roleIn($this->organizationA, $member));
        $this->assertSame('manager', $this->roleIn($this->organizationA, $onlyInB));
        $this->assertSame('member', $this->roleIn($organizationB, $onlyInB));
        $this->assertSame('admin', $this->roleIn($this->organizationA, $organizationAdmin));
        $this->assertSame('admin', $this->roleIn($this->organizationA, $platformAdmin));
        $this->assertTrue($platformAdmin->fresh()?->isPlatformAdmin());
        $this->assertSame('member', $this->roleIn($this->organizationA, $plainUser));
        $this->assertFalse($onlyInB->fresh()?->can(Permission::CompartmentOpen->value, $organizationB));

        $events = EloquentStoredEvent::query()->count();
        $this->upgrade($upgrade);
        $this->assertSame($events, EloquentStoredEvent::query()->count());
    }

    private function upgrade(string $upgrade): void
    {
        if ($upgrade === 'command') {
            $this->artisan('platform-admins:upgrade')->assertSuccessful();

            return;
        }

        (require database_path('migrations/2026_12_25_000001_make_managers_organization_managers.php'))->up();
    }

    private function roleIn(Organization $organization, User $user): ?string
    {
        return $organization->members()->whereKey($user->id)->first()?->getRelationValue('pivot')->getAttribute('role');
    }

    private function grantDeprecatedRole(User $user): void
    {
        UserRoleAggregate::retrieve(UserRoleAggregate::aggregateUuidFor($user->id))
            ->grantRole($user->id, Role::LEGACY_MANAGER, null, now())
            ->persist();
        $user->flushPermissionCache();
    }

    private function actingInA(User $user): void
    {
        $this->actingAs($user);
        Filament::setTenant($this->organizationA);
    }

    private function platformAdmin(): User
    {
        $admin = User::factory()->create();
        $admin->makeAdmin();

        return $admin;
    }

    private function organizationB(): Organization
    {
        config()->set('organizations.multi_organization', true);

        return Organization::query()->create(['name' => 'Stadtwerke', 'slug' => 'stadtwerke']);
    }

    private function compartmentIn(Organization $organization): Compartment
    {
        return Compartment::factory()->for(LockerBank::factory()->create(['organization_id' => $organization->id]))->create();
    }

    /**
     * The email of an admin is the way into the account. So the server checks
     * the rights again under the lock: the target may have become an admin
     * after the page checked them.
     */
    public function test_a_manager_cannot_change_the_email_of_a_person_who_becomes_an_admin_at_that_moment(): void
    {
        $member = User::factory()->create(['email' => 'before@example.com']);
        $this->actingInA($this->manager);
        $page = Livewire::test(EditUser::class, ['record' => $member->getKey()])->fillForm(['email' => 'after@example.com']);
        $isPromoted = false;
        DB::listen(function (QueryExecuted $query) use ($member, &$isPromoted): void {
            if (! $isPromoted && str_ends_with($query->sql, 'for no key update')) {
                $isPromoted = true;
                app(OrganizationMembershipService::class)->changeRole($this->organizationA, User::query()->findOrFail($member->id), OrganizationRole::Admin);
            }
        });

        $page->call('save')->assertForbidden();

        $this->assertTrue($isPromoted);
        $this->assertSame('before@example.com', $member->refresh()->email);
    }

    public function test_the_panel_warns_before_an_organization_loses_its_last_alert_recipient(): void
    {
        config()->set('organizations.multi_organization', true);
        $warning = __('After this, nobody gets the help requests and locker alerts of :organization.', ['organization' => $this->organizationA->name]);
        $platformAdmin = User::factory()->withoutOrganization()->create();
        $platformAdmin->makeAdmin();
        $this->actingInA($platformAdmin);
        $mount = fn (User $user): Testable => Livewire::test(EditUser::class, ['record' => $user->getKey()])->mountAction('removeManager');

        $mount($this->manager)->assertMountedActionModalSee($warning);

        $otherManager = $this->makeManagerOf($this->organizationA);
        $mount($this->manager)->assertMountedActionModalDontSee($warning);

        // A platform admin who is a member still gets the alerts.
        app(OrganizationMembershipService::class)->changeRole($this->organizationA, $otherManager, OrganizationRole::Member);
        $this->manager->makeAdmin();
        $mount($this->manager)->assertMountedActionModalDontSee($warning);

        // The warning does not stop the change.
        $this->revokePlatformAdmin($this->manager);
        $mount($this->manager)->assertMountedActionModalSee($warning)->callMountedAction()->assertHasNoActionErrors();
        $this->assertFalse($this->manager->refresh()->isManagerOfOrganization($this->organizationA->id));
    }

    #[DataProvider('modes')]
    public function test_the_seeded_manager_has_the_role_in_both_modes(bool $multiOrganization): void
    {
        config()->set('organizations.multi_organization', $multiOrganization);

        $this->seed(DatabaseSeeder::class);

        $manager = User::query()->where('email', 'manager@example.com')->sole();
        $this->assertTrue($manager->isManagerOfOrganization($this->organizationA->id));
    }
}
