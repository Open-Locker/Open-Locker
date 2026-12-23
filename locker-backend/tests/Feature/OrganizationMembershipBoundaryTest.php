<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\Permission;
use App\Exceptions\OrganizationMismatchException;
use App\Models\Compartment;
use App\Models\Group;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Mqtt\Publishers\OpenCompartmentCommandPublisher;
use App\Services\CompartmentAccessService;
use App\Services\CompartmentStatusBroadcastService;
use App\Services\GroupAccessService;
use App\Services\OrganizationContext;
use App\Services\OrganizationMembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpMqtt\Client\Facades\MQTT;
use Tests\Fakes\FakeMqttClient;
use Tests\TestCase;

/**
 * ADR-0067 decision 4: a user gets compartments only from organizations they
 * belong to. A grant on a compartment of another organization is refused
 * (#489) and gives nothing.
 */
class OrganizationMembershipBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private User $installationAdmin;

    private User $memberB;

    private Organization $organizationB;

    private Compartment $compartmentOfA;

    protected function setUp(): void
    {
        parent::setUp();

        MQTT::shouldReceive('connection')->andReturn(new FakeMqttClient);
        $this->mock(OpenCompartmentCommandPublisher::class, function ($mock): void {
            $mock->shouldReceive('publish')->never();
        });
        config()->set('organizations.multi_organization', true);

        $this->installationAdmin = User::factory()->create();
        $this->installationAdmin->makeAdmin();

        User::factory()->create(['email' => 'admin-b@example.com']);
        $this->artisan('organizations:create', ['name' => 'Stadtwerke', '--slug' => 'stadtwerke', '--admin' => 'admin-b@example.com'])
            ->assertSuccessful();
        $this->organizationB = Organization::query()->where('slug', 'stadtwerke')->firstOrFail();
        $this->memberB = User::factory()->withoutOrganization()->create();
        app(OrganizationMembershipService::class)->addMember($this->organizationB, $this->memberB);

        // The default organization owns this compartment. The member of B is not in it.
        $this->compartmentOfA = Compartment::factory()->create();
    }

    public function test_a_direct_grant_outside_the_users_organizations_is_refused(): void
    {
        try {
            app(CompartmentAccessService::class)->grantAccess($this->memberB, $this->compartmentOfA, actor: $this->installationAdmin);
            $this->fail('The grant outside the organizations of the user was not refused.');
        } catch (OrganizationMismatchException) {
            // #489: the service refuses the grant.
        }

        $this->assertNoAccessToCompartmentOfA();
    }

    public function test_a_group_grant_outside_the_users_organizations_is_refused(): void
    {
        $groups = app(GroupAccessService::class);
        $group = $groups->createGroup('Hausmeister', actor: $this->installationAdmin, organization: $this->organizationB);
        $groups->addUser(Group::query()->findOrFail($group->id), $this->memberB, actor: $this->installationAdmin);

        try {
            $groups->grantCompartmentAccess(Group::query()->findOrFail($group->id), $this->compartmentOfA, actor: $this->installationAdmin);
            $this->fail('The group grant on a compartment of another organization was not refused.');
        } catch (OrganizationMismatchException) {
            // #489: the service refuses the grant.
        }

        $this->assertNoAccessToCompartmentOfA();
    }

    /**
     * The services refuse such grants, but old events and old rows can hold
     * them, and the database does not refuse them (ADR-0067 decision 3). The
     * read paths must give nothing for them.
     */
    public function test_a_stored_direct_grant_for_a_non_member_gives_no_access(): void
    {
        DB::table('compartment_accesses')->insert([
            'user_id' => $this->memberB->id,
            'compartment_id' => $this->compartmentOfA->id,
            'organization_id' => $this->compartmentOfA->organization_id,
            'granted_at' => now(),
        ]);

        $this->assertNoAccessToCompartmentOfA();
    }

    public function test_a_stored_group_membership_for_a_non_member_gives_no_access(): void
    {
        $groups = app(GroupAccessService::class);
        $group = $groups->createGroup('Hausmeister', actor: $this->installationAdmin, organization: $this->compartmentOfA->organization);
        DB::table('group_user')->insert([
            'group_id' => $group->id,
            'user_id' => $this->memberB->id,
            'organization_id' => $this->compartmentOfA->organization_id,
            'added_at' => now(),
        ]);
        $groups->grantCompartmentAccess(Group::query()->findOrFail($group->id), $this->compartmentOfA, actor: $this->installationAdmin);

        // The projector derives the group access row; the read paths refuse it.
        $this->assertDatabaseHas('user_group_compartment_accesses', ['user_id' => $this->memberB->id, 'compartment_id' => $this->compartmentOfA->id]);
        $this->assertNoAccessToCompartmentOfA();
    }

    public function test_a_group_grant_reaches_only_the_members_of_the_group(): void
    {
        $groups = app(GroupAccessService::class);
        $compartmentOfB = Compartment::factory()->for(LockerBank::factory()->create(['organization_id' => $this->organizationB->id]))->create();
        $teammate = User::factory()->withoutOrganization()->create();
        app(OrganizationMembershipService::class)->addMember($this->organizationB, $teammate);
        $group = Group::query()->findOrFail($groups->createGroup('Team', actor: $this->installationAdmin, organization: $this->organizationB)->id);
        $groups->addUser($group, $teammate, actor: $this->installationAdmin);
        $groups->grantCompartmentAccess($group, $compartmentOfB, actor: $this->installationAdmin);

        $access = app(CompartmentAccessService::class);
        $compartmentIds = fn (User $user): array => $access->accessibleLockerBanksFor($user)->flatMap->compartments->map(fn (Compartment $compartment): string => (string) $compartment->id)->all();

        $this->assertSame([(string) $compartmentOfB->id], $compartmentIds($teammate));
        $this->assertSame([], $compartmentIds($this->memberB), 'A member of B outside the group sees the group compartment.');
    }

    /**
     * ADR-0067 decision 11: an organization in the Gate arguments decides the
     * organization, not the organization context.
     */
    public function test_the_gate_uses_the_organization_argument_before_the_context(): void
    {
        $adminOfB = User::query()->where('email', 'admin-b@example.com')->firstOrFail();
        $organizationA = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
        $context = app(OrganizationContext::class);

        $context->set($organizationA);
        $this->assertTrue($adminOfB->can(Permission::GroupsManage->value, $this->organizationB));

        $context->set($this->organizationB);
        $this->assertFalse($adminOfB->can(Permission::GroupsManage->value, $organizationA));
    }

    private function assertNoAccessToCompartmentOfA(): void
    {
        $access = app(CompartmentAccessService::class);
        $this->assertFalse($access->hasActiveAccess($this->memberB, $this->compartmentOfA));
        $this->assertNotContains(
            (string) $this->compartmentOfA->id,
            $access->accessibleLockerBanksFor($this->memberB)->flatMap->compartments->map(fn (Compartment $compartment): string => (string) $compartment->id)->all(),
        );

        $this->actingAs($this->memberB)
            ->getJson(route('compartments.accessible'))
            ->assertOk()
            ->assertJsonMissing(['id' => (string) $this->compartmentOfA->id]);

        $this->actingAs($this->memberB)
            ->postJson(route('compartments.open', $this->compartmentOfA->id))
            ->assertForbidden();

        // Realtime notes and status must not reach the member of B either.
        $broadcasts = app(CompartmentStatusBroadcastService::class);
        $this->assertNotContains($this->memberB->id, $broadcasts->recipientUserIdsForCompartment($this->compartmentOfA));
        $this->assertNotContains($this->memberB->id, $broadcasts->recipientUserIdsForLockerBank($this->compartmentOfA->lockerBank));
    }
}
