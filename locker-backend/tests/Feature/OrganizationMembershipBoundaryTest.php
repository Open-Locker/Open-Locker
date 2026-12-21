<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Compartment;
use App\Models\Organization;
use App\Models\User;
use App\Mqtt\Publishers\OpenCompartmentCommandPublisher;
use App\Services\CompartmentAccessService;
use App\Services\CompartmentStatusBroadcastService;
use App\Services\GroupAccessService;
use App\Services\OrganizationMembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpMqtt\Client\Facades\MQTT;
use Tests\Fakes\FakeMqttClient;
use Tests\TestCase;

/**
 * ADR-0067 decision 4: a user gets compartments only from organizations they
 * belong to. A grant on a compartment of another organization gives nothing.
 */
class OrganizationMembershipBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private User $installationAdmin;

    private User $memberB;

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
        $organizationB = Organization::query()->where('slug', 'stadtwerke')->firstOrFail();
        $this->memberB = User::factory()->withoutOrganization()->create();
        app(OrganizationMembershipService::class)->addMember($organizationB, $this->memberB);

        // The default organization owns this compartment. The member of B is not in it.
        $this->compartmentOfA = Compartment::factory()->create();
    }

    public function test_a_direct_grant_outside_the_users_organizations_gives_no_access(): void
    {
        app(CompartmentAccessService::class)->grantAccess($this->memberB, $this->compartmentOfA, actor: $this->installationAdmin);

        $this->assertNoAccessToCompartmentOfA();
    }

    public function test_a_group_grant_outside_the_users_organizations_gives_no_access(): void
    {
        $groups = app(GroupAccessService::class);
        $group = $groups->createGroup('Hausmeister', actor: $this->installationAdmin);
        $groups->addUser($group, $this->memberB, actor: $this->installationAdmin);
        $groups->grantCompartmentAccess($group, $this->compartmentOfA, actor: $this->installationAdmin);

        $this->assertNoAccessToCompartmentOfA();
    }

    private function assertNoAccessToCompartmentOfA(): void
    {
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
