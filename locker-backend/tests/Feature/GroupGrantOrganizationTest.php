<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\OrganizationMismatchException;
use App\Models\Compartment;
use App\Models\CompartmentAccess;
use App\Models\Group;
use App\Models\GroupCompartmentAccess;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Projectors\CompartmentAccessProjector;
use App\Projectors\GroupProjector;
use App\Services\CompartmentAccessService;
use App\Services\GroupAccessService;
use App\Services\OrganizationContext;
use App\Services\OrganizationMembershipService;
use App\StorableEvents\CompartmentAccessGranted;
use App\StorableEvents\CompartmentAccessRevoked;
use App\StorableEvents\GroupArchived;
use App\StorableEvents\GroupCompartmentAccessGranted;
use App\StorableEvents\GroupCompartmentAccessRevoked;
use App\StorableEvents\GroupCreated;
use App\StorableEvents\UserAddedToGroup;
use App\StorableEvents\UserRemovedFromGroup;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\EventSourcing\Facades\Projectionist;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\TestCase;

/**
 * Multi-org 2.3 (#489): groups, group grants, group memberships and direct
 * grants belong to one organization (ADR-0067 decisions 3, 7 and 8).
 */
class GroupGrantOrganizationTest extends TestCase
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

    public function test_a_new_group_belongs_to_the_context_organization(): void
    {
        app(OrganizationContext::class)->set($this->organizationB);

        $group = $this->groupService()->createGroup('Team B', actor: $this->admin);

        $this->assertSame($this->organizationB->id, $group->organization_id);
        $this->assertDatabaseHas('groups', ['id' => $group->id, 'organization_id' => $this->organizationB->id]);
        $this->assertSame($this->organizationB->id, $this->latestProperties(GroupCreated::class)['organizationId'] ?? null);
    }

    public function test_a_group_of_one_organization_cannot_get_a_compartment_of_another(): void
    {
        $group = $this->groupOfDefault();
        $compartment = $this->compartmentOfB();

        try {
            $this->groupService()->grantCompartmentAccess($group, $compartment, actor: $this->admin);
            $this->fail('The grant across organizations was not refused.');
        } catch (OrganizationMismatchException $exception) {
            $this->assertSame('The compartment belongs to another organization than the group.', $exception->getMessage());
        }

        $this->assertDatabaseMissing('stored_events', ['event_class' => GroupCompartmentAccessGranted::class]);
        $this->assertDatabaseMissing('group_compartment_accesses', ['compartment_id' => $compartment->id]);
    }

    public function test_a_user_outside_the_organization_cannot_get_a_direct_grant(): void
    {
        $user = User::factory()->create();
        $compartment = $this->compartmentOfB();

        $this->expectException(OrganizationMismatchException::class);
        $this->expectExceptionMessage('The user is not a member of the organization of the compartment.');

        try {
            $this->access()->grantAccess($user, $compartment, actor: $this->admin);
        } finally {
            $this->assertDatabaseMissing('stored_events', ['event_class' => CompartmentAccessGranted::class]);
        }
    }

    public function test_a_user_outside_the_organization_cannot_join_a_group(): void
    {
        $user = User::factory()->create();
        $group = $this->groupOfB();

        $this->expectException(OrganizationMismatchException::class);
        $this->expectExceptionMessage('The user is not a member of the organization of the group.');

        try {
            $this->groupService()->addUser($group, $user, actor: $this->admin);
        } finally {
            $this->assertDatabaseMissing('stored_events', ['event_class' => UserAddedToGroup::class]);
        }
    }

    public function test_the_database_refuses_a_group_grant_across_organizations(): void
    {
        $group = $this->groupOfDefault();
        $compartment = $this->compartmentOfB();

        $this->expectException(QueryException::class);

        DB::table('group_compartment_accesses')->insert([
            'group_id' => $group->id,
            'compartment_id' => $compartment->id,
            'organization_id' => $this->organizationB->id,
            'granted_at' => now(),
        ]);
    }

    public function test_the_database_refuses_a_direct_grant_to_a_user_outside_the_organization(): void
    {
        $user = User::factory()->create();
        $compartment = $this->compartmentOfB();

        $this->expectException(QueryException::class);

        DB::table('compartment_accesses')->insert([
            'user_id' => $user->id,
            'compartment_id' => $compartment->id,
            'organization_id' => $this->organizationB->id,
            'granted_at' => now(),
        ]);
    }

    public function test_the_database_refuses_a_group_member_outside_the_organization(): void
    {
        $user = User::factory()->create();
        $group = $this->groupOfB();

        $this->expectException(QueryException::class);

        DB::table('group_user')->insert([
            'group_id' => $group->id,
            'user_id' => $user->id,
            'organization_id' => $this->organizationB->id,
            'added_at' => now(),
        ]);
    }

    public function test_group_and_grant_events_record_the_organization(): void
    {
        $user = $this->memberOfB();
        $compartment = $this->compartmentOfB();
        $group = $this->groupOfB();

        $this->groupService()->addUser($group, $user, actor: $this->admin);
        $this->groupService()->grantCompartmentAccess($group, $compartment, actor: $this->admin);
        $this->groupService()->revokeCompartmentAccess($group, $compartment, actor: $this->admin);
        $this->groupService()->removeUser($group, $user, actor: $this->admin);
        $this->groupService()->archiveGroup($group->refresh(), actor: $this->admin);
        $this->access()->grantAccess($user, $compartment, actor: $this->admin);
        $this->access()->revokeAccess($user, $compartment, actor: $this->admin);

        foreach ([
            UserAddedToGroup::class,
            GroupCompartmentAccessGranted::class,
            GroupCompartmentAccessRevoked::class,
            UserRemovedFromGroup::class,
            GroupArchived::class,
            CompartmentAccessGranted::class,
            CompartmentAccessRevoked::class,
        ] as $eventClass) {
            $this->assertSame($this->organizationB->id, $this->latestProperties($eventClass)['organizationId'] ?? null, $eventClass);
        }

        $this->assertDatabaseHas('group_user', ['group_id' => $group->id, 'user_id' => $user->id, 'organization_id' => $this->organizationB->id]);
        $this->assertDatabaseHas('group_compartment_accesses', ['group_id' => $group->id, 'compartment_id' => $compartment->id, 'organization_id' => $this->organizationB->id]);
        $this->assertDatabaseHas('compartment_accesses', ['user_id' => $user->id, 'compartment_id' => $compartment->id, 'organization_id' => $this->organizationB->id]);
    }

    public function test_events_with_and_without_the_organization_replay_to_the_same_rows(): void
    {
        $user = $this->memberOfB();
        $compartment = $this->compartmentOfB();
        $group = $this->groupOfB();
        $this->groupService()->addUser($group, $user, actor: $this->admin);
        $this->groupService()->grantCompartmentAccess($group, $compartment, actor: $this->admin);
        $this->access()->grantAccess($user, $compartment, actor: $this->admin);

        $before = $this->grantRows();

        // Old events have no organizationId. The projectors take it from the
        // group and the compartment, not from the context.
        foreach ([UserAddedToGroup::class, GroupCompartmentAccessGranted::class, CompartmentAccessGranted::class] as $eventClass) {
            $event = EloquentStoredEvent::query()->where('event_class', $eventClass)->latest('id')->firstOrFail();
            $properties = $event->event_properties;
            unset($properties['organizationId']);
            $event->event_properties = $properties;
            $event->save();
        }

        app(OrganizationContext::class)->set($this->defaultOrganization());
        Projectionist::replay(collect([app(GroupProjector::class), app(CompartmentAccessProjector::class)]));

        $this->assertEquals($before, $this->grantRows());
    }

    public function test_an_old_group_created_event_replays_into_the_default_organization(): void
    {
        $group = $this->groupOfDefault();

        $event = EloquentStoredEvent::query()->where('event_class', GroupCreated::class)->latest('id')->firstOrFail();
        $properties = $event->event_properties;
        unset($properties['organizationId']);
        $event->event_properties = $properties;
        $event->save();

        app(OrganizationContext::class)->set($this->organizationB);
        Projectionist::replay(collect([app(GroupProjector::class)]));

        $this->assertDatabaseHas('groups', ['id' => $group->id, 'organization_id' => $this->defaultOrganization()->id]);
    }

    public function test_a_replay_skips_a_grant_across_organizations_from_old_events(): void
    {
        $outsider = User::factory()->create();
        $compartment = $this->compartmentOfB();
        $group = $this->groupOfDefault();

        // Events of the time before #489, when nothing refused these grants.
        event(new CompartmentAccessGranted(
            userId: $outsider->id,
            actorUserId: $this->admin->id,
            compartmentUuid: (string) $compartment->id,
            grantedAt: now()->toIso8601String(),
        ));
        event(new GroupCompartmentAccessGranted(
            groupUuid: (string) $group->id,
            compartmentUuid: (string) $compartment->id,
            actorUserId: $this->admin->id,
            grantedAt: now()->toIso8601String(),
        ));
        event(new UserAddedToGroup(
            groupUuid: (string) $this->groupOfB()->id,
            userId: $outsider->id,
            actorUserId: $this->admin->id,
            addedAt: now()->toIso8601String(),
        ));

        Projectionist::replay(collect([app(GroupProjector::class), app(CompartmentAccessProjector::class)]));

        $this->assertSame(0, CompartmentAccess::query()->count());
        $this->assertSame(0, GroupCompartmentAccess::query()->count());
        $this->assertDatabaseMissing('group_user', ['user_id' => $outsider->id]);
    }

    private function groupService(): GroupAccessService
    {
        return app(GroupAccessService::class);
    }

    private function access(): CompartmentAccessService
    {
        return app(CompartmentAccessService::class);
    }

    private function groupOfB(): Group
    {
        $group = $this->groupService()->createGroup('Team B', actor: $this->admin, organization: $this->organizationB);

        return Group::query()->findOrFail($group->id);
    }

    private function groupOfDefault(): Group
    {
        $group = $this->groupService()->createGroup('Team A', actor: $this->admin, organization: $this->defaultOrganization());

        return Group::query()->findOrFail($group->id);
    }

    private function compartmentOfB(): Compartment
    {
        return Compartment::factory()
            ->for(LockerBank::factory()->create(['organization_id' => $this->organizationB->id]))
            ->create();
    }

    private function memberOfB(): User
    {
        $user = User::factory()->create();
        app(OrganizationMembershipService::class)->addMember($this->organizationB, $user);

        return $user;
    }

    private function defaultOrganization(): Organization
    {
        return Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function grantRows(): array
    {
        $rows = [];

        foreach ([
            'group_user' => ['group_id', 'user_id', 'organization_id', 'revoked_at'],
            'group_compartment_accesses' => ['group_id', 'compartment_id', 'organization_id', 'revoked_at'],
            'compartment_accesses' => ['user_id', 'compartment_id', 'organization_id', 'revoked_at'],
            'user_group_compartment_accesses' => ['user_id', 'compartment_id', 'group_id'],
        ] as $table => $columns) {
            $rows[$table] = DB::table($table)->orderBy($columns[0])->orderBy($columns[1])->get($columns)
                ->map(fn (object $row): array => (array) $row)
                ->all();
        }

        return $rows;
    }

    /**
     * @param  class-string  $eventClass
     * @return array<string, mixed>
     */
    private function latestProperties(string $eventClass): array
    {
        return EloquentStoredEvent::query()->where('event_class', $eventClass)->latest('id')->firstOrFail()->event_properties;
    }
}
