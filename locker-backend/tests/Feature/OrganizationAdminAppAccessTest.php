<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrganizationRole;
use App\Models\Compartment;
use App\Models\Group;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Mqtt\Publishers\OpenCompartmentCommandPublisher;
use App\Services\CompartmentAccessService;
use App\Services\CompartmentStatusBroadcastService;
use App\Services\GroupAccessService;
use App\Services\OrganizationMembershipService;
use App\Services\UserAdministrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpMqtt\Client\Facades\MQTT;
use Tests\Fakes\FakeMqttClient;
use Tests\TestCase;

/**
 * In the app, an organization admin sees every compartment of the own
 * organizations (ADR-0067 decision 14) and may open it (decision 10). In
 * other organizations, the grants decide.
 */
class OrganizationAdminAppAccessTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organizationA;

    private Organization $organizationB;

    private User $installationAdmin;

    /** @var list<Compartment> */
    private array $compartmentsOfA;

    /** @var list<Compartment> */
    private array $compartmentsOfB;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('organizations.multi_organization', true);

        $this->installationAdmin = User::factory()->create();
        $this->installationAdmin->makeAdmin();

        $this->organizationA = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
        User::factory()->create(['email' => 'first-admin-b@example.com']);
        $this->artisan('organizations:create', ['name' => 'Stadtwerke', '--slug' => 'stadtwerke', '--admin' => 'first-admin-b@example.com'])
            ->assertSuccessful();
        $this->organizationB = Organization::query()->where('slug', 'stadtwerke')->firstOrFail();

        $this->compartmentsOfA = $this->bankWithCompartments($this->organizationA, 'Bank A', 3);
        $this->compartmentsOfB = [
            ...$this->bankWithCompartments($this->organizationB, 'Bank B1', 2),
            ...$this->bankWithCompartments($this->organizationB, 'Bank B2', 2),
        ];
    }

    public function test_an_organization_admin_sees_every_compartment_of_the_own_organization_only(): void
    {
        $adminB = $this->userIn($this->organizationB, OrganizationRole::Admin);

        $this->assertSame($this->ids($this->compartmentsOfB), $this->listedCompartmentIds($adminB));
    }

    public function test_an_admin_of_one_organization_sees_only_granted_compartments_of_another(): void
    {
        $user = $this->userIn($this->organizationB, OrganizationRole::Admin);
        app(OrganizationMembershipService::class)->addMember($this->organizationA, $user);
        $this->grantDirectly($user, $this->compartmentsOfA[0]);
        $this->grantThroughGroup($user, $this->organizationA, $this->compartmentsOfA[1]);

        $this->assertSame(
            $this->ids([$this->compartmentsOfA[0], $this->compartmentsOfA[1], ...$this->compartmentsOfB]),
            $this->listedCompartmentIds($user),
        );
    }

    public function test_a_plain_member_sees_only_granted_compartments(): void
    {
        $member = $this->userIn($this->organizationB, OrganizationRole::Member);
        $this->assertSame([], $this->listedCompartmentIds($member));

        $this->grantDirectly($member, $this->compartmentsOfB[0]);
        $this->grantThroughGroup($member, $this->organizationB, $this->compartmentsOfB[2]);

        $this->assertSame(
            $this->ids([$this->compartmentsOfB[0], $this->compartmentsOfB[2]]),
            $this->listedCompartmentIds($member),
        );
    }

    public function test_an_organization_admin_uses_a_compartment_without_a_grant(): void
    {
        MQTT::shouldReceive('connection')->andReturn(new FakeMqttClient);
        $this->mock(OpenCompartmentCommandPublisher::class, function ($mock): void {
            $mock->shouldReceive('publish')->once();
        });
        $adminB = $this->userIn($this->organizationB, OrganizationRole::Admin);
        [$compartment] = $this->compartmentsOfB;
        [$compartmentOfA] = $this->compartmentsOfA;
        $this->actingAs($adminB);

        $commandId = $this->postJson(route('compartments.open', $compartment->id))->assertStatus(202)->json('command_id');
        $this->getJson(route('compartments.open-status', ['commandId' => $commandId]))->assertOk();
        $this->putJson(route('compartments.content-note.update', $compartment->id), ['note' => 'Bohrmaschine'])->assertOk();
        $this->postJson(route('compartments.help-requests.store', $compartment->id), ['message' => 'Die Tür klemmt.'])->assertStatus(202);

        $this->postJson(route('compartments.open', $compartmentOfA->id))->assertForbidden();
        $this->putJson(route('compartments.content-note.update', $compartmentOfA->id), ['note' => 'Bohrmaschine'])->assertForbidden();
        $this->postJson(route('compartments.help-requests.store', $compartmentOfA->id), ['message' => 'Die Tür klemmt.'])->assertForbidden();
    }

    /**
     * The rights come from the database in each request, so the next request
     * after the change already has the new rights.
     */
    public function test_the_list_and_the_open_right_end_at_once_with_the_admin_role(): void
    {
        MQTT::shouldReceive('connection')->andReturn(new FakeMqttClient);
        $user = $this->userIn($this->organizationB, OrganizationRole::Admin);
        [$granted, $other] = $this->compartmentsOfB;
        $this->grantDirectly($user, $granted);
        $this->assertSame($this->ids($this->compartmentsOfB), $this->listedCompartmentIds($user));
        $this->assertSame(202, $this->openStatus($user, $other));

        app(UserAdministrationService::class)->changeOrganizationRole($this->installationAdmin, $user, $this->organizationB, OrganizationRole::Member);

        $this->assertSame($this->ids([$granted]), $this->listedCompartmentIds($user));
        $this->assertSame(202, $this->openStatus($user, $granted));
        $this->assertSame(403, $this->openStatus($user, $other));
    }

    public function test_the_list_and_the_open_right_end_at_once_with_the_membership(): void
    {
        MQTT::shouldReceive('connection')->andReturn(new FakeMqttClient);
        $admin = $this->userIn($this->organizationB, OrganizationRole::Admin);
        $member = $this->userIn($this->organizationB, OrganizationRole::Member);
        app(OrganizationMembershipService::class)->addMember($this->organizationA, $member);
        $this->grantDirectly($member, $this->compartmentsOfA[0]);
        $this->grantDirectly($member, $this->compartmentsOfB[0]);
        $this->grantThroughGroup($member, $this->organizationB, $this->compartmentsOfB[1]);
        $this->assertSame($this->ids([$this->compartmentsOfA[0], $this->compartmentsOfB[0], $this->compartmentsOfB[1]]), $this->listedCompartmentIds($member));

        app(UserAdministrationService::class)->removeMembers($this->installationAdmin, $this->organizationB, [$admin, $member]);

        $this->assertSame([], $this->listedCompartmentIds($admin));
        $this->assertSame($this->ids([$this->compartmentsOfA[0]]), $this->listedCompartmentIds($member));
        $this->assertSame(403, $this->openStatus($admin, $this->compartmentsOfB[0]));
        $this->assertSame(403, $this->openStatus($member, $this->compartmentsOfB[0]));
        $this->assertSame(403, $this->openStatus($member, $this->compartmentsOfB[1]));
        $this->assertSame(202, $this->openStatus($member, $this->compartmentsOfA[0]));
        $receivers = app(CompartmentStatusBroadcastService::class)->recipientUserIdsForCompartment($this->compartmentsOfB[0]);
        $this->assertNotContains($admin->id, $receivers);
        $this->assertNotContains($member->id, $receivers);
    }

    public function test_the_list_needs_no_extra_query_for_more_banks_or_compartments(): void
    {
        $adminB = $this->userIn($this->organizationB, OrganizationRole::Admin);
        $before = $this->listQueryCount($adminB);

        $this->bankWithCompartments($this->organizationB, 'Bank B3', 4);
        $this->bankWithCompartments($this->organizationB, 'Bank B4', 4);

        $this->assertSame($before, $this->listQueryCount($adminB));
    }

    private function userIn(Organization $organization, OrganizationRole $role): User
    {
        $user = User::factory()->withoutOrganization()->create();
        app(OrganizationMembershipService::class)->addMember($organization, $user, null, $role);

        return $user;
    }

    /**
     * @return list<Compartment>
     */
    private function bankWithCompartments(Organization $organization, string $name, int $count): array
    {
        $bank = LockerBank::factory()->create(['organization_id' => $organization->id, 'name' => $name]);

        return array_map(
            static fn (int $number): Compartment => Compartment::factory()->for($bank)->create(['number' => $number]),
            range(1, $count),
        );
    }

    private function grantDirectly(User $user, Compartment $compartment): void
    {
        app(CompartmentAccessService::class)->grantAccess($user, $compartment, actor: $this->installationAdmin);
    }

    private function grantThroughGroup(User $user, Organization $organization, Compartment $compartment): void
    {
        $groups = app(GroupAccessService::class);
        $group = Group::query()->findOrFail($groups->createGroup('Team', actor: $this->installationAdmin, organization: $organization)->id);
        $groups->addUser($group, $user, actor: $this->installationAdmin);
        $groups->grantCompartmentAccess($group, $compartment, actor: $this->installationAdmin);
    }

    /**
     * The user is loaded again for each request, as in production.
     *
     * @return list<string>
     */
    private function listedCompartmentIds(User $user): array
    {
        /** @var list<string> $ids */
        $ids = $this->actingAs(User::query()->findOrFail($user->id))
            ->getJson(route('compartments.accessible'))
            ->assertOk()
            ->json('locker_banks.*.compartments.*.id');

        return $ids;
    }

    private function openStatus(User $user, Compartment $compartment): int
    {
        return $this->actingAs(User::query()->findOrFail($user->id))
            ->postJson(route('compartments.open', $compartment->id))
            ->status();
    }

    private function listQueryCount(User $user): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->listedCompartmentIds($user);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    /**
     * @param  list<Compartment>  $compartments
     * @return list<string>
     */
    private function ids(array $compartments): array
    {
        return array_map(static fn (Compartment $compartment): string => (string) $compartment->id, $compartments);
    }
}
