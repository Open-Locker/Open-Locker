<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrganizationRole;
use App\Enums\Role;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\Organization;
use App\Models\User;
use App\Services\OrganizationMembershipService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * The panel warns before a deletion, a removal or a role change leaves an
 * organization with nobody who gets its help requests and locker alerts
 * (ADR-0067 decision 12). The change stays allowed. OrganizationManagerTest
 * covers "Remove manager role".
 */
class AlertRecipientWarningTest extends TestCase
{
    use RefreshDatabase;

    private Organization $library;

    private Organization $club;

    private User $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('organizations.multi_organization', true);
        Filament::setCurrentPanel('admin');
        $this->library = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
        $this->club = Organization::query()->create(['name' => 'Sportverein', 'slug' => 'sportverein']);
        $this->platformAdmin = User::factory()->withoutOrganization()->create();
        $this->platformAdmin->makeAdmin();
        $this->actingIn($this->library, $this->platformAdmin);
    }

    #[TestWith(['delete'])]
    #[TestWith(['removeFromOrganization'])]
    public function test_the_loss_of_the_last_recipient_shows_a_warning(string $action): void
    {
        $manager = $this->personIn($this->library, OrganizationRole::Manager);
        $member = $this->personIn($this->library);

        $this->edit($manager)->mountAction($action)->assertMountedActionModalSee($this->warning('Bibliothek'));
        $this->edit($member)->mountAction($action)->assertMountedActionModalDontSee($this->warning('Bibliothek'));

        // A platform admin who is a member also gets the alerts, and loses them here.
        $member->makeAdmin();
        $this->edit($manager)->mountAction($action)->assertMountedActionModalDontSee($this->warning('Bibliothek'));
        $this->membership($manager, $this->library, OrganizationRole::Member);
        $this->edit($member)->mountAction($action)->assertMountedActionModalSee($this->warning('Bibliothek'))
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertFalse($member->isMemberOfOrganization($this->library->id));
    }

    #[TestWith(['delete'])]
    #[TestWith(['removeFromOrganization'])]
    public function test_a_selection_can_hold_all_recipients_together(string $action): void
    {
        $first = $this->personIn($this->library, OrganizationRole::Manager);
        $second = $this->personIn($this->library, OrganizationRole::Admin);
        $member = $this->personIn($this->library);

        $this->mountBulk($action, [$first, $member])->assertMountedActionModalDontSee($this->warning('Bibliothek'));
        $this->mountBulk($action, [$first, $second])->assertMountedActionModalSee($this->warning('Bibliothek'))
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame([$member->id], $this->library->members()->pluck('users.id')->all());
    }

    public function test_a_deletion_looks_at_each_organization_and_a_removal_only_at_one(): void
    {
        $manager = $this->personIn($this->library);
        app(OrganizationMembershipService::class)->addMember($this->club, $manager, null, OrganizationRole::Manager);

        $this->edit($manager)->mountAction('delete')->assertMountedActionModalSee($this->warning('Sportverein'));
        $this->edit($manager)->mountAction('removeFromOrganization')->assertMountedActionModalDontSee($this->warning('Sportverein'));

        $this->membership($manager, $this->library, OrganizationRole::Manager);
        $this->edit($manager)->mountAction('delete')->assertMountedActionModalSee($this->warning('Bibliothek, Sportverein'));
    }

    public function test_the_warning_names_no_organization_that_the_actor_may_not_see(): void
    {
        config()->set('organizations.multi_organization', false);
        $actor = $this->personIn($this->library, OrganizationRole::Manager);
        $member = $this->personIn($this->library);
        app(OrganizationMembershipService::class)->addMember($this->club, $member, null, OrganizationRole::Manager);
        $this->actingIn($this->library, $actor);

        $this->mountBulk('delete', [$member])->assertMountedActionModalDontSee('Sportverein');
    }

    public function test_a_role_change_warns_only_when_the_new_role_ends_the_alerts(): void
    {
        config()->set('organizations.multi_organization', false);
        $manager = $this->personIn($this->library, OrganizationRole::Manager);

        $page = $this->edit($manager)->mountAction('changeRole')->assertMountedActionModalDontSee($this->warning('Bibliothek'));
        $page->setActionData(['role' => Role::PlatformAdmin->value])->assertMountedActionModalDontSee($this->warning('Bibliothek'));
        $page->setActionData(['role' => Role::User->value])->assertMountedActionModalSee($this->warning('Bibliothek'));
        $page->setActionData(['role' => OrganizationRole::Manager->value])->assertMountedActionModalDontSee($this->warning('Bibliothek'));

        $second = $this->personIn($this->library, OrganizationRole::Manager);
        $this->edit($manager)->mountAction('changeRole')->setActionData(['role' => Role::User->value])
            ->assertMountedActionModalDontSee($this->warning('Bibliothek'));

        $this->membership($second, $this->library, OrganizationRole::Member);
        $this->edit($manager)->mountAction('changeRole')->setActionData(['role' => Role::User->value])
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertFalse($manager->fresh()?->isManagerOfOrganization($this->library->id));
    }

    /**
     * With several organizations, only the platform admin role goes away. The
     * role in each organization stays, and so do the alerts that come from it.
     */
    public function test_a_platform_admin_loses_the_alerts_of_the_organizations_without_another_role(): void
    {
        $person = $this->personIn($this->library);
        app(OrganizationMembershipService::class)->addMember($this->club, $person, null, OrganizationRole::Manager);
        $person->makeAdmin();

        $this->edit($person)->mountAction('changeRole')
            ->assertMountedActionModalDontSee($this->warning('Bibliothek'))
            ->setActionData(['role' => Role::User->value])
            ->assertMountedActionModalSee($this->warning('Bibliothek'))
            ->assertMountedActionModalDontSee('Sportverein');
    }

    public function test_the_warning_is_german_in_the_german_panel(): void
    {
        $manager = $this->personIn($this->library, OrganizationRole::Manager);
        app()->setLocale('de');

        $this->edit($manager)->mountAction('delete')
            ->assertMountedActionModalSee('Danach erhält niemand mehr die Hilfeanfragen und Warnungen zu Schließfächern von Bibliothek.');
    }

    private function actingIn(Organization $organization, User $user): void
    {
        $this->library->update(['name' => 'Bibliothek']);
        $this->actingAs($user);
        Filament::setTenant($organization);
    }

    private function edit(User $user): Testable
    {
        return Livewire::test(EditUser::class, ['record' => $user->getKey()]);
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

    private function warning(string $organizations): string
    {
        return __('After this, nobody gets the help requests and locker alerts of :organization.', ['organization' => $organizations]);
    }

    private function personIn(Organization $organization, OrganizationRole $role = OrganizationRole::Member): User
    {
        $user = User::factory()->withoutOrganization()->create();
        app(OrganizationMembershipService::class)->addMember($organization, $user, null, $role);

        return $user;
    }

    private function membership(User $user, Organization $organization, OrganizationRole $role): void
    {
        app(OrganizationMembershipService::class)->changeRole($organization, $user, $role);
    }
}
