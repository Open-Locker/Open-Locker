<?php

declare(strict_types=1);

namespace Tests\Feature;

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
use App\Services\GroupAccessService;
use App\Services\OrganizationMembershipService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Multi-org 2.3 (#489): a grant picker offers only groups, compartments and
 * users that the service and the composite foreign keys accept.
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

    public function test_the_compartment_picker_of_a_user_offers_only_compartments_of_their_organizations(): void
    {
        $user = $this->memberOf($this->organizationB);
        $compartmentOfB = $this->compartmentIn($this->organizationB);
        $compartmentOfDefault = Compartment::factory()->create();

        $options = $this->pickerOptions(UserCompartmentAccessesRelationManager::class, 'grantableCompartmentOptions', $user, EditUser::class);

        $this->assertArrayHasKey((string) $compartmentOfB->id, $options);
        $this->assertArrayNotHasKey((string) $compartmentOfDefault->id, $options);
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
