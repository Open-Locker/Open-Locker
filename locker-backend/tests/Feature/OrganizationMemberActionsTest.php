<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrganizationRole;
use App\Enums\Role;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\Organization;
use App\Models\User;
use App\Services\OrganizationMembershipService;
use App\Services\UserAdministrationService;
use Closure;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\MakesManagers;
use Tests\TestCase;

/**
 * #486 and #487 in the admin panel: the actions on the Users screen, their
 * texts and refusals. OrganizationMemberRemovalTest covers the service.
 */
class OrganizationMemberActionsTest extends TestCase
{
    use MakesManagers;
    use RefreshDatabase;

    private Organization $library;

    private Organization $club;

    private User $platformAdmin;

    private User $clubAdmin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('organizations.multi_organization', true);
        Filament::setCurrentPanel('admin');
        $this->library = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
        $this->club = Organization::query()->create(['name' => 'Sportverein', 'slug' => 'sportverein']);
        $this->platformAdmin = User::factory()->withoutOrganization()->create();
        $this->platformAdmin->makeAdmin();
        $this->clubAdmin = $this->userIn($this->club, OrganizationRole::Admin);
        $this->member = $this->userIn($this->club);
    }

    public function test_a_platform_admin_gives_and_takes_the_organization_admin_role(): void
    {
        $this->actingInClub($this->platformAdmin);

        $this->editPage($this->member)
            ->assertActionHidden('removeOrganizationAdmin')
            ->callAction('makeOrganizationAdmin')
            ->assertNotified(__('Role updated'))
            ->assertActionHidden('makeOrganizationAdmin')
            ->assertActionVisible('removeOrganizationAdmin');
        $this->assertTrue($this->member->fresh()?->isAdminOfOrganization($this->club->id));
        $this->assertSame([__('Organization admin')], UserResource::roleLabels($this->member->refresh()));

        $this->editPage($this->member)->callAction('removeOrganizationAdmin')->assertNotified(__('Role updated'));
        $this->assertFalse($this->member->fresh()?->isAdminAnywhere());
        $this->assertTrue($this->member->fresh()?->isMemberOfOrganization($this->club->id));
    }

    public function test_a_platform_admin_removes_a_member_and_goes_back_to_the_list(): void
    {
        app(OrganizationMembershipService::class)->addMember($this->library, $this->member);
        $this->actingInClub($this->platformAdmin);

        $this->editPage($this->member)
            ->mountAction('removeFromOrganization')
            ->assertMountedActionModalSee(__(':name loses all compartment access and group memberships in :organization. The account and other organizations stay the same.', ['name' => $this->member->fullName(), 'organization' => 'Sportverein']))
            ->callMountedAction()
            ->assertNotified(__('Removed from organization'))
            ->assertRedirect(UserResource::getUrl('index'));

        $this->assertSame([$this->library->id], $this->member->fresh()?->organizationIds());
        Livewire::test(ListUsers::class)->assertCanNotSeeTableRecords([$this->member])->assertCanSeeTableRecords([$this->clubAdmin]);
        $this->get(UserResource::getUrl('edit', ['record' => $this->member], tenant: $this->club))->assertNotFound();
    }

    public function test_a_platform_admin_removes_several_members_at_once(): void
    {
        $second = $this->userIn($this->club);
        $this->actingInClub($this->platformAdmin);

        $this->bulk('removeFromOrganization', [$this->member, $second])->assertNotified(__('Removed from organization'));

        $this->assertSame([$this->clubAdmin->id], $this->club->members()->pluck('users.id')->all());
        $this->assertNotNull($this->member->fresh());
    }

    public function test_each_action_warns_when_the_organization_loses_its_last_admin(): void
    {
        $this->actingInClub($this->platformAdmin);
        $mounted = fn (): array => [
            'role' => $this->editPage($this->clubAdmin)->mountAction('removeOrganizationAdmin'),
            'removal' => $this->editPage($this->clubAdmin)->mountAction('removeFromOrganization'),
            'deletion' => $this->editPage($this->clubAdmin)->mountAction('delete'),
            'removal of a selection' => $this->mountBulk('removeFromOrganization', [$this->member, $this->clubAdmin]),
            'deletion of a selection' => $this->mountBulk('delete', [$this->member, $this->clubAdmin]),
        ];

        foreach ($mounted() as $component) {
            $component->assertMountedActionModalSee($this->warning('Sportverein'));
        }

        $this->userIn($this->club, OrganizationRole::Admin);
        foreach ($mounted() as $component) {
            $component->assertMountedActionModalDontSee($this->warning('Sportverein'));
        }
    }

    /**
     * The warning does not stop the change (ADR-0067 decision 13).
     */
    public function test_the_last_organization_admin_can_go_after_the_warning(): void
    {
        $this->actingInClub($this->platformAdmin);

        $this->editPage($this->clubAdmin)->callAction('removeFromOrganization')->assertNotified(__('Removed from organization'));

        $this->assertFalse($this->clubAdmin->fresh()?->isMemberOfOrganization($this->club->id));
        $this->get(UserResource::getUrl('index', tenant: $this->club))->assertOk();
    }

    /**
     * A name is data of the user, so the dialog must not run it as HTML.
     */
    public function test_the_confirmation_escapes_names(): void
    {
        $this->clubAdmin->update(['first_name' => '<img src=x>']);
        $this->club->update(['name' => '<b>Club</b>']);
        $this->actingInClub($this->platformAdmin);

        $this->assertStringNotContainsString('<img', UserResource::confirmation($this->clubAdmin->fullName(), [$this->clubAdmin])->toHtml());
        $this->assertStringNotContainsString('<b>', UserResource::confirmation('', [$this->clubAdmin])->toHtml());
    }

    /**
     * ADR-0067 decision 17: no text shows an organization to a person who may
     * not see it.
     */
    public function test_the_warning_does_not_name_an_organization_that_the_actor_may_not_see(): void
    {
        $adminOfLibrary = $this->userIn($this->library, OrganizationRole::Admin);
        app(OrganizationMembershipService::class)->addMember($this->club, $adminOfLibrary);
        $this->actingInClub($this->clubAdmin);

        $this->assertStringNotContainsString($this->library->name, UserResource::confirmation('Text', [$adminOfLibrary])->toHtml());
        $this->editPage($adminOfLibrary)
            ->mountAction('removeFromOrganization')
            ->assertMountedActionModalDontSee($this->warning($this->library->name));
    }

    public function test_an_organization_admin_removes_members_but_no_other_admin(): void
    {
        $second = $this->userIn($this->club, OrganizationRole::Admin);
        $this->actingInClub($this->clubAdmin);

        foreach ([$second, $this->clubAdmin] as $admin) {
            $this->editPage($admin)->assertActionHidden('removeFromOrganization');
            $this->assertNothingChanges(fn () => $this->craft(EditUser::class, ['record' => $admin->getKey()], 'removeFromOrganization'), 'removal of an admin');
        }
        // All or none: the selection also has an admin.
        $this->bulk('removeFromOrganization', [$this->member, $second])
            ->assertNotified(Notification::make()
                ->title(__('Cannot remove from organization'))
                ->body(__('You may not remove at least one of the selected people. Nobody was removed.'))
                ->danger());
        $this->assertTrue($this->member->fresh()?->isMemberOfOrganization($this->club->id));

        $this->editPage($this->member)->callAction('removeFromOrganization')->assertNotified(__('Removed from organization'));
        $this->assertFalse($this->member->fresh()?->isMemberOfOrganization($this->club->id));
        $this->assertNotNull($this->member->fresh());
    }

    /**
     * A deletion reaches every organization, so a manager removes people from
     * the own organization instead (ADR-0067 decision 20).
     */
    public function test_a_manager_removes_members_but_deletes_no_account(): void
    {
        $manager = $this->makeManagerOf($this->library);
        $otherManager = $this->makeManagerOf($this->library);
        $admin = $this->userIn($this->library, OrganizationRole::Admin);
        [$reader, $second] = [$this->userIn($this->library), $this->userIn($this->library)];
        $this->actingAs($manager);
        Filament::setTenant($this->library);

        Livewire::test(ListUsers::class)
            ->assertActionVisible(TestAction::make('removeFromOrganization')->table()->bulk())
            ->assertActionHidden(TestAction::make('delete')->table()->bulk());
        $this->assertNothingChanges(fn () => $this->craft(ListUsers::class, [], 'delete', ['table' => true, 'bulk' => true], selected: [$reader]), 'deletion by a manager');

        foreach ([$manager, $otherManager, $admin] as $refused) {
            $this->editPage($refused)->assertActionHidden('removeFromOrganization');
            $this->assertNothingChanges(fn () => $this->craft(ListUsers::class, [], 'removeFromOrganization', ['table' => true, 'bulk' => true], selected: [$reader, $refused]), 'removal of a role holder');
        }

        $this->editPage($reader)->assertActionHidden('delete')->callAction('removeFromOrganization');
        $this->bulk('removeFromOrganization', [$second])->assertNotified(__('Removed from organization'));
        foreach ([$reader, $second] as $removed) {
            $this->assertNotNull($removed->fresh());
            $this->assertFalse($removed->fresh()?->isMemberOfOrganization($this->library->id));
        }
    }

    public function test_with_one_organization_a_manager_deletes_accounts_as_before(): void
    {
        $this->clubAdmin->delete();
        $this->member->delete();
        $this->club->delete();
        config()->set('organizations.multi_organization', false);
        $manager = $this->makeManagerOf($this->library);
        [$reader, $second] = [$this->userIn($this->library), $this->userIn($this->library)];
        $this->actingAs($manager);
        Filament::setTenant($this->library);

        $this->editPage($reader)->assertActionHidden('removeFromOrganization')->callAction('delete');
        $this->bulk('delete', [$second]);

        $this->assertNull($reader->fresh());
        $this->assertNull($second->fresh());
    }

    public function test_a_platform_admin_gives_and_takes_the_manager_role_of_one_organization(): void
    {
        app(OrganizationMembershipService::class)->addMember($this->library, $this->member);
        $this->actingInClub($this->platformAdmin);

        $this->editPage($this->clubAdmin)->assertActionHidden('makeManager')->assertActionHidden('removeManager');
        $this->editPage($this->member)
            ->assertActionHidden('removeManager')
            ->callAction('makeManager')
            ->assertNotified(__('Role updated'))
            ->assertActionHidden('makeManager')
            ->assertActionVisible('makeOrganizationAdmin');
        $this->assertTrue($this->member->fresh()?->isManagerOfOrganization($this->club->id));
        $this->assertFalse($this->member->fresh()?->isManagerOfOrganization($this->library->id));
        $this->assertSame([__('Manager')], UserResource::roleLabels($this->member->refresh()));

        $this->editPage($this->member)->callAction('removeManager')->assertNotified(__('Role updated'));
        $this->assertFalse($this->member->fresh()?->isManagerOfOrganization($this->club->id));
        $this->assertTrue($this->member->fresh()?->isMemberOfOrganization($this->club->id));
    }

    /**
     * With the mode on, the manager role belongs to one organization, so the
     * installation role picker does not offer it.
     */
    public function test_the_installation_role_picker_offers_no_manager_with_multi_organization_mode(): void
    {
        $this->actingInClub($this->platformAdmin);

        $this->editPage($this->member)
            ->callAction('changeRole', data: ['role' => OrganizationRole::Manager->value])
            ->assertHasActionErrors(['role']);

        $this->assertFalse($this->member->fresh()?->isManagerOfOrganization($this->club->id));
    }

    /**
     * ADR-0067 decision 20: the last membership is gone, but the account
     * stays. Only a platform admin finds and deletes it.
     */
    public function test_a_platform_admin_finds_and_deletes_an_account_without_an_organization(): void
    {
        app(UserAdministrationService::class)->removeMembers($this->platformAdmin, $this->club, [$this->member]);
        $this->actingInClub($this->platformAdmin);

        Livewire::test(ListUsers::class)
            ->assertCanNotSeeTableRecords([$this->member])
            ->set('activeTab', ListUsers::WITHOUT_ORGANIZATION)
            ->assertCanSeeTableRecords([$this->member])
            ->assertCanNotSeeTableRecords([$this->clubAdmin])
            ->assertActionHidden(TestAction::make('removeFromOrganization')->table()->bulk());
        $this->get(UserResource::getUrl('edit', ['record' => $this->member], tenant: $this->club))->assertOk();
        $this->editPage($this->member)
            ->assertActionHidden('makeOrganizationAdmin')
            ->assertActionHidden('removeFromOrganization')
            ->callAction('delete');

        $this->assertNull($this->member->fresh());
    }

    public function test_only_a_platform_admin_sees_accounts_without_an_organization(): void
    {
        app(UserAdministrationService::class)->removeMembers($this->platformAdmin, $this->club, [$this->member]);
        $manager = $this->makeManagerOf($this->library);

        foreach ([[$this->clubAdmin, $this->club], [$manager, $this->library]] as [$actor, $tenant]) {
            $this->actingAs($actor)->get(UserResource::getUrl('edit', ['record' => $this->member], tenant: $tenant))->assertNotFound();
            Filament::setTenant($tenant);
            $list = Livewire::test(ListUsers::class);
            $this->assertSame([], $list->instance()->getTabs());
            $list->set('activeTab', ListUsers::WITHOUT_ORGANIZATION)->assertCanNotSeeTableRecords([$this->member]);
        }
    }

    public function test_a_removed_person_joins_again_with_the_same_email(): void
    {
        $administration = app(UserAdministrationService::class);
        $administration->removeMembers($this->platformAdmin, $this->club, [$this->member]);
        $this->actingInClub($this->clubAdmin);

        $user = $administration->createMember(['email' => $this->member->email, 'first_name' => 'X', 'last_name' => 'Y', 'password' => 'unused'], $this->clubAdmin->id);

        $this->assertTrue($user->is($this->member));
        $this->assertTrue($user->isMemberOfOrganization($this->club->id));
    }

    public function test_a_deletion_says_that_it_reaches_every_organization(): void
    {
        $this->actingInClub($this->platformAdmin);

        $this->editPage($this->member)
            ->mountAction('delete')
            ->assertMountedActionModalSee(__('This deletes the account of :name in all organizations. This cannot be undone.', ['name' => $this->member->fullName()]));
        Livewire::test(ListUsers::class)
            ->selectTableRecords([$this->member->getKey()])
            ->mountAction(TestAction::make('delete')->table()->bulk())
            ->assertMountedActionModalSee(__('This deletes the selected accounts in all organizations. This cannot be undone.'));
    }

    public function test_an_organization_role_cannot_delete_an_account_or_change_a_role(): void
    {
        $manager = $this->makeManagerOf($this->club);

        foreach ([$this->clubAdmin, $manager] as $actor) {
            $this->assertCannotDeleteOrChangeRoles($actor, [$this->member, $manager, $actor]);
        }
    }

    /**
     * @param  list<User>  $targets
     */
    private function assertCannotDeleteOrChangeRoles(User $actor, array $targets): void
    {
        $this->actingInClub($actor);

        foreach ($targets as $target) {
            foreach (['delete', 'makeOrganizationAdmin', 'removeOrganizationAdmin', 'makeManager', 'removeManager', 'changeRole'] as $action) {
                $this->assertNothingChanges(fn () => $this->craft(EditUser::class, ['record' => $target->getKey()], $action, data: ['role' => Role::PlatformAdmin->value]), $action);
                $this->editPage($target)->assertActionHidden($action);
            }
        }
        $this->assertNothingChanges(fn () => $this->craft(ListUsers::class, [], 'delete', ['table' => true, 'bulk' => true], selected: [$this->member]), 'delete (bulk)');

        Livewire::test(ListUsers::class)->assertActionHidden(TestAction::make('delete')->table()->bulk());
    }

    public function test_with_one_organization_the_panel_has_no_organization_actions(): void
    {
        $this->clubAdmin->delete();
        $this->member->delete();
        $this->club->delete();
        config()->set('organizations.multi_organization', false);
        $member = $this->userIn($this->library);
        $this->actingAs($this->platformAdmin);
        Filament::setTenant($this->library);

        $this->editPage($member)
            ->assertActionHidden('makeOrganizationAdmin')
            ->assertActionHidden('removeOrganizationAdmin')
            ->assertActionHidden('removeFromOrganization')
            ->assertActionVisible('changeRole')
            ->mountAction('delete')
            ->assertMountedActionModalSee(__('filament-actions::modal.confirmation'));
        Livewire::test(ListUsers::class)
            ->assertActionHidden(TestAction::make('removeFromOrganization')->table()->bulk())
            ->assertActionVisible(TestAction::make('delete')->table()->bulk());
        // The tab shows only when there is such an account.
        app(OrganizationMembershipService::class)->addMember($this->library, $this->platformAdmin);
        $this->assertSame([], Livewire::test(ListUsers::class)->instance()->getTabs());
        User::factory()->withoutOrganization()->create();
        $this->assertCount(2, Livewire::test(ListUsers::class)->instance()->getTabs());

        foreach (['makeOrganizationAdmin', 'removeFromOrganization'] as $action) {
            $this->assertNothingChanges(fn () => $this->craft(EditUser::class, ['record' => $member->getKey()], $action), $action);
        }
    }

    /**
     * The rights come from the database in each request, so a page that is
     * still open stops at the next click.
     */
    public function test_an_open_panel_page_stops_when_the_admin_loses_the_role(): void
    {
        $second = $this->userIn($this->club, OrganizationRole::Admin);
        $url = UserResource::getUrl('index', tenant: $this->club);
        $html = (string) $this->actingAs($second)->get($url)->assertOk()->getContent();
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $snapshots);
        $snapshot = collect($snapshots[1])->map(fn (string $value): string => html_entity_decode($value, ENT_QUOTES))->first(fn (string $value): bool => str_contains($value, 'selectedTableRecords'));
        $this->assertIsString($snapshot);
        $click = fn () => $this->actingAs($second->fresh() ?? $second)
            ->withHeaders(['X-Livewire' => '1', 'Referer' => $url])
            ->postJson(Livewire::getUpdateUri(), ['components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['path' => '', 'method' => '$refresh', 'params' => []]]]]]);
        $click()->assertOk();

        app(UserAdministrationService::class)->changeOrganizationRole($this->platformAdmin, $second, $this->club, OrganizationRole::Member);

        $this->assertContains($click()->status(), [403, 404]);
        $this->assertContains($this->actingAs($second->fresh() ?? $second)->get($url)->status(), [403, 404]);
    }

    private function actingInClub(User $user): void
    {
        $this->actingAs($user);
        Filament::setTenant($this->club);
    }

    private function editPage(User $user): Testable
    {
        return Livewire::test(EditUser::class, ['record' => $user->getKey()]);
    }

    /**
     * @param  list<User>  $users
     */
    private function bulk(string $action, array $users): Testable
    {
        return Livewire::test(ListUsers::class)
            ->selectTableRecords(array_map(fn (User $user): mixed => $user->getKey(), $users))
            ->callAction(TestAction::make($action)->table()->bulk());
    }

    /**
     * @param  list<User>  $users
     */
    private function mountBulk(string $action, array $users): Testable
    {
        return Livewire::test(ListUsers::class)
            ->selectTableRecords(array_map(fn (User $user): mixed => $user->getKey(), $users))
            ->mountAction(TestAction::make($action)->table()->bulk());
    }

    private function warning(string $organization): string
    {
        $key = collect(array_keys((array) json_decode((string) file_get_contents(lang_path('de.json')), true)))
            ->sole(fn (string $key): bool => str_contains($key, 'will have no organization admin after this'));

        return trans_choice($key, 1, ['organizations' => $organization]);
    }

    /**
     * Calls a hidden action as a crafted request could: with the normal
     * mount, and with a forged mounted action that skips the mount checks.
     *
     * @param  class-string  $page
     * @param  array<string, mixed>  $parameters
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $data
     * @param  list<User>  $selected
     */
    private function craft(string $page, array $parameters, string $action, array $context = [], array $data = [], array $selected = []): void
    {
        $component = fn (): Testable => $selected === []
            ? Livewire::test($page, $parameters)
            : Livewire::test($page, $parameters)->set('selectedTableRecords', array_map(fn (User $user): string => (string) $user->id, $selected));

        foreach ([
            fn () => $component()->call('mountAction', $action, [], $context)->call('callMountedAction'),
            fn () => $component()->set('mountedActions', [['name' => $action, 'arguments' => [], 'context' => $context, 'data' => $data]])->call('callMountedAction'),
        ] as $call) {
            rescue($call, report: false);
        }
    }

    private function assertNothingChanges(Closure $attempt, string $case): void
    {
        $rows = fn (): array => [
            DB::table('users')->count(),
            DB::table('stored_events')->count(),
            DB::table('organization_user')->orderBy('user_id')->get()->all(),
        ];
        $before = $rows();

        $attempt();

        $this->assertEquals($before, $rows(), $case);
    }

    private function userIn(Organization $organization, OrganizationRole $role = OrganizationRole::Member): User
    {
        $user = User::factory()->withoutOrganization()->create();
        app(OrganizationMembershipService::class)->addMember($organization, $user, null, $role);

        return $user;
    }
}
