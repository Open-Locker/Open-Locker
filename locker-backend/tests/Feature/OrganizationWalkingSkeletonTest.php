<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\CompartmentOpenRequestStatus;
use App\Enums\OrganizationRole;
use App\Filament\Resources\LockerBankResource;
use App\Filament\Resources\LockerBankResource\Pages\CreateLockerBank;
use App\Models\Compartment;
use App\Models\CompartmentOpenRequest;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Mqtt\Publishers\OpenCompartmentCommandPublisher;
use App\Services\CompartmentAccessService;
use App\Services\LockerProvisioningService;
use App\Services\OrganizationMembershipService;
use App\StorableEvents\CompartmentOpeningRequested;
use App\StorableEvents\DeviceEventReceived;
use App\StorableEvents\LockerProvisioningTokenIssued;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PhpMqtt\Client\Facades\MQTT;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\Fakes\FakeMqttClient;
use Tests\TestCase;

/**
 * The walking skeleton, end to end: organization B gets an admin and a locker
 * bank, the admin of A cannot see it, and a member of B opens a compartment
 * of it from the app until the door event comes back.
 */
class OrganizationWalkingSkeletonTest extends TestCase
{
    use RefreshDatabase;

    public function test_organization_b_runs_its_own_locker_bank_end_to_end(): void
    {
        MQTT::shouldReceive('connection')->andReturn(new FakeMqttClient);
        $this->mock(OpenCompartmentCommandPublisher::class, function ($mock): void {
            $mock->shouldReceive('publish')->once();
        });
        config()->set('organizations.multi_organization', true);
        Filament::setCurrentPanel('admin');

        $organizationA = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
        $installationAdmin = User::factory()->create();
        $installationAdmin->makeAdmin();
        $adminA = User::factory()->withoutOrganization()->create();
        app(OrganizationMembershipService::class)->addMember($organizationA, $adminA, null, OrganizationRole::Admin);
        $adminB = User::factory()->create(['email' => 'admin-b@example.com']);
        $memberB = User::factory()->create();

        // Part 1: the platform operator makes organization B and its admin.
        $this->artisan('organizations:create', ['name' => 'Stadtwerke', '--slug' => 'stadtwerke', '--admin' => 'admin-b@example.com'])
            ->assertSuccessful();
        $organizationB = Organization::query()->where('slug', 'stadtwerke')->firstOrFail();
        app(OrganizationMembershipService::class)->addMember($organizationB, $memberB);

        // Part 2 and 3: the admin of B creates a bank in tenant B and issues its token.
        $this->actingAs($adminB);
        Filament::setTenant($organizationB);
        Livewire::test(CreateLockerBank::class)
            ->fillForm(['name' => 'Bahnhof Ost'])
            ->call('create')
            ->assertHasNoFormErrors();
        $bankB = LockerBank::query()->where('name', 'Bahnhof Ost')->firstOrFail();
        $this->assertSame($organizationB->id, $bankB->organization_id);
        $compartment = Compartment::factory()->create(['locker_bank_id' => $bankB->id, 'number' => 1]);
        app(LockerProvisioningService::class)->restart($bankB, $adminB);
        $tokenEvent = EloquentStoredEvent::query()->where('event_class', LockerProvisioningTokenIssued::class)->latest('id')->firstOrFail();
        $this->assertSame($organizationB->id, $tokenEvent->event_properties['organizationId'] ?? null);

        // Part 3: the admin of A does not find the bank of B.
        $this->actingAs($adminA)
            ->get(LockerBankResource::getUrl('edit', ['record' => $bankB], tenant: $organizationA))
            ->assertNotFound();

        // Part 4: a member of B opens the compartment from the app.
        app(CompartmentAccessService::class)->grantAccess($memberB, $compartment, actor: $installationAdmin);
        $compartmentOfA = Compartment::factory()->create();

        $this->actingAs($memberB, 'web')
            ->getJson(route('compartments.accessible'))
            ->assertOk()
            ->assertJsonFragment(['id' => (string) $compartment->id])
            ->assertJsonMissing(['id' => (string) $compartmentOfA->id]);

        $this->actingAs($memberB)
            ->postJson(route('compartments.open', $compartmentOfA->id))
            ->assertForbidden();

        $this->actingAs($memberB)
            ->postJson(route('compartments.open', $compartment->id))
            ->assertStatus(202);

        $commandId = (string) EloquentStoredEvent::query()
            ->where('event_class', CompartmentOpeningRequested::class)
            ->latest('id')
            ->firstOrFail()
            ->event_properties['commandId'];

        // The locker client reports the door of the bank of B as opened.
        event(new DeviceEventReceived(
            lockerBankUuid: $bankB->id,
            event: 'compartment_open_detected',
            eventId: null,
            timestamp: now()->toIso8601String(),
            data: ['compartment_number' => 1, 'transaction_id' => $commandId, 'outcome' => 'opened', 'detection_ms' => 480],
        ));

        $request = CompartmentOpenRequest::query()->find($commandId);
        $this->assertNotNull($request);
        $this->assertSame(CompartmentOpenRequestStatus::Opened, $request->status);
        $this->assertSame($organizationB->id, $request->compartment?->lockerBank?->organization_id);
    }
}
