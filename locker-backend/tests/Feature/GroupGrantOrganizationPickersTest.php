<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\OrganizationMismatchException;
use App\Filament\Resources\CompartmentResource\Pages\ViewCompartment;
use App\Filament\Resources\CompartmentResource\RelationManagers\GroupAccessesRelationManager;
use App\Filament\Resources\CompartmentResource\RelationManagers\UserAccessesRelationManager;
use App\Filament\Resources\GroupResource\Pages\EditGroup;
use App\Filament\Resources\GroupResource\RelationManagers\CompartmentAccessesRelationManager as GroupCompartmentAccessesRelationManager;
use App\Filament\Resources\GroupResource\RelationManagers\MembersRelationManager;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\RelationManagers\CompartmentAccessesRelationManager as UserCompartmentAccessesRelationManager;
use App\Models\Compartment;
use App\Models\Group;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Services\CompartmentAccessService;
use App\Services\GroupAccessService;
use App\Services\OrganizationMembershipService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Multi-org 2.3 (#489): a grant picker offers only groups, compartments and
 * users that the services accept.
 */
class GroupGrantOrganizationPickersTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organizationB;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizationB = Organization::query()->create(['name' => 'Stadtwerke', 'slug' => 'stadtwerke']);
        $this->admin = User::factory()->create();
        $this->admin->makeAdmin();
    }

    public function test_the_compartment_picker_of_a_group_offers_only_compartments_of_its_organization(): void
    {
        $group = $this->groupIn($this->organizationB);
        $compartmentOfB = $this->compartmentIn($this->organizationB);
        $compartmentOfDefault = Compartment::factory()->create();

        $options = $this->pickerOptions(GroupCompartmentAccessesRelationManager::class, 'grantableCompartmentOptions', $group, EditGroup::class);

        $this->assertArrayHasKey((string) $compartmentOfB->id, $options);
        $this->assertArrayNotHasKey((string) $compartmentOfDefault->id, $options);
    }

    public function test_the_member_picker_of_a_group_offers_only_members_of_its_organization(): void
    {
        $group = $this->groupIn($this->organizationB);
        $memberOfB = $this->memberOf($this->organizationB);
        $memberOfDefault = User::factory()->create();

        $options = $this->pickerOptions(MembersRelationManager::class, 'addableUserOptions', $group, EditGroup::class);

        $this->assertArrayHasKey((string) $memberOfB->id, $options);
        $this->assertArrayNotHasKey((string) $memberOfDefault->id, $options);
    }

    public function test_the_group_picker_of_a_compartment_offers_only_groups_of_its_organization(): void
    {
        $compartment = $this->compartmentIn($this->organizationB);
        $groupOfB = $this->groupIn($this->organizationB);
        $groupOfDefault = $this->groupIn(Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail());

        $options = $this->pickerOptions(GroupAccessesRelationManager::class, 'grantableGroupOptions', $compartment, ViewCompartment::class);

        $this->assertArrayHasKey((string) $groupOfB->id, $options);
        $this->assertArrayNotHasKey((string) $groupOfDefault->id, $options);
    }

    public function test_the_user_picker_of_a_compartment_offers_only_members_of_its_organization(): void
    {
        $compartment = $this->compartmentIn($this->organizationB);
        $memberOfB = $this->memberOf($this->organizationB);
        $memberOfDefault = User::factory()->create();

        $options = $this->pickerOptions(UserAccessesRelationManager::class, 'grantableUserOptions', $compartment, ViewCompartment::class);

        $this->assertArrayHasKey((string) $memberOfB->id, $options);
        $this->assertArrayNotHasKey((string) $memberOfDefault->id, $options);
    }

    /**
     * #490: a user can be a member of several organizations. The picker
     * offers only compartments of the tenant.
     */
    public function test_the_compartment_picker_of_a_user_offers_only_compartments_of_the_tenant(): void
    {
        $user = $this->memberOf($this->organizationB);
        app(OrganizationMembershipService::class)->addMember(Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail(), $user);
        $compartmentOfB = $this->compartmentIn($this->organizationB);
        $compartmentOfDefault = Compartment::factory()->create();
        $this->actingAs($this->admin);
        Filament::setTenant($this->organizationB);

        $options = $this->pickerOptions(UserCompartmentAccessesRelationManager::class, 'grantableCompartmentOptions', $user, EditUser::class);

        $this->assertArrayHasKey((string) $compartmentOfB->id, $options);
        $this->assertArrayNotHasKey((string) $compartmentOfDefault->id, $options);
    }

    /**
     * The picker checks the organization when the form is sent. A membership
     * can still end before the service runs. The service then refuses the
     * grant. The action grants the other picked records and names the
     * refused one in a danger notification, not an error page.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function grantActions(): iterable
    {
        yield 'compartment to a group' => ['groupCompartment'];
        yield 'member to a group' => ['groupMember'];
        yield 'group to a compartment' => ['compartmentGroup'];
        yield 'user to a compartment' => ['compartmentUser'];
        yield 'compartment to a user' => ['userCompartment'];
    }

    #[DataProvider('grantActions')]
    public function test_a_refused_grant_is_named_and_the_others_are_granted(string $case): void
    {
        $group = $this->groupIn($this->organizationB);
        $compartment = $this->compartmentIn($this->organizationB);
        $member = $this->memberOf($this->organizationB);
        $refusedGroup = Group::query()->findOrFail(app(GroupAccessService::class)->createGroup('Refused team', actor: $this->admin, organization: $this->organizationB)->id);
        $refusedCompartment = $this->compartmentIn($this->organizationB);
        $refusedMember = $this->memberOf($this->organizationB);

        [$relationManager, $ownerRecord, $pageClass, $field, $granted, $refused, $refusedLabel, $service, $method] = match ($case) {
            'groupCompartment' => [GroupCompartmentAccessesRelationManager::class, $group, EditGroup::class, 'compartment_ids', $compartment, $refusedCompartment, $refusedCompartment->lockerBank->name.' / #1', GroupAccessService::class, 'grantCompartmentAccess'],
            'groupMember' => [MembersRelationManager::class, $group, EditGroup::class, 'user_ids', $member, $refusedMember, $refusedMember->fullName().' ('.$refusedMember->email.')', GroupAccessService::class, 'addUser'],
            'compartmentGroup' => [GroupAccessesRelationManager::class, $compartment, ViewCompartment::class, 'group_ids', $group, $refusedGroup, 'Refused team', GroupAccessService::class, 'grantCompartmentAccess'],
            'compartmentUser' => [UserAccessesRelationManager::class, $compartment, ViewCompartment::class, 'user_ids', $member, $refusedMember, $refusedMember->fullName().' ('.$refusedMember->email.')', CompartmentAccessService::class, 'grantAccess'],
            'userCompartment' => [UserCompartmentAccessesRelationManager::class, $member, EditUser::class, 'compartment_ids', $compartment, $refusedCompartment, $refusedCompartment->lockerBank->name.' / #1', CompartmentAccessService::class, 'grantAccess'],
        };
        $this->actingAs($this->admin);
        Filament::setTenant($this->organizationB);
        $isRefused = fn (mixed ...$arguments): bool => collect($arguments)->contains(fn (mixed $argument): bool => $argument instanceof Model && $argument->is($refused));
        $realService = app($service);
        $this->partialMock($service, function (MockInterface $mock) use ($method, $isRefused, $realService): void {
            $mock->shouldReceive($method)->withArgs($isRefused)->andThrow(OrganizationMismatchException::userNotMemberOfGroupOrganization());
            $mock->shouldReceive($method)->withArgs(fn (mixed ...$arguments): bool => ! $isRefused(...$arguments))->andReturnUsing($realService->$method(...));
        });

        Livewire::actingAs($this->admin)
            ->test($relationManager, [
                'ownerRecord' => $ownerRecord,
                'pageClass' => $pageClass,
            ])
            ->callAction(TestAction::make($case === 'groupMember' ? 'addMember' : 'grantAccess')->table(), data: [
                $field => [(string) $refused->getKey(), (string) $granted->getKey()],
            ])
            ->assertHasNoActionErrors()
            ->assertNotified(Notification::make()
                ->title(__('Access not granted'))
                ->body(__('Not granted: :records. :reason', [
                    'records' => $refusedLabel,
                    'reason' => __('The user is not a member of the organization of the group.'),
                ]))
                ->danger());

        $this->assertSame(1, DB::table('compartment_accesses')->count() + DB::table('group_compartment_accesses')->count() + DB::table('group_user')->count());
    }

    /**
     * @param  class-string  $relationManager
     * @param  class-string  $pageClass
     * @return array<int|string, string>
     */
    private function pickerOptions(string $relationManager, string $method, Model $ownerRecord, string $pageClass): array
    {
        $component = Livewire::actingAs($this->admin)->test($relationManager, [
            'ownerRecord' => $ownerRecord,
            'pageClass' => $pageClass,
        ]);

        $reflection = new ReflectionMethod($relationManager, $method);

        return $reflection->invoke($component->instance());
    }

    private function groupIn(Organization $organization): Group
    {
        $group = app(GroupAccessService::class)->createGroup('Team '.$organization->slug, actor: $this->admin, organization: $organization);

        return Group::query()->findOrFail($group->id);
    }

    private function compartmentIn(Organization $organization): Compartment
    {
        return Compartment::factory()
            ->for(LockerBank::factory()->create(['organization_id' => $organization->id]))
            ->create();
    }

    /**
     * A member of the organization only, without the default membership.
     */
    private function memberOf(Organization $organization): User
    {
        $user = User::factory()->withoutOrganization()->create();
        app(OrganizationMembershipService::class)->addMember($organization, $user);

        return $user;
    }
}
