<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrganizationRole;
use App\Enums\Permission;
use App\Models\Compartment;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Mqtt\Handlers\CompartmentSnapshotHandler;
use App\Projectors\CompartmentProjector;
use App\Reactors\CommandResponseReactor;
use App\Services\CompartmentService;
use App\Services\OrganizationContext;
use App\Services\OrganizationMembershipService;
use App\StorableEvents\CommandResponseReceived;
use App\StorableEvents\CompartmentContentNoteUpdated;
use App\StorableEvents\CompartmentDoorStateChanged;
use App\StorableEvents\CompartmentOpeningFailed;
use App\StorableEvents\CompartmentOpeningRequested;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PhpMqtt\Client\Facades\MQTT;
use Spatie\EventSourcing\Facades\Projectionist;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\Fakes\FakeMqttClient;
use Tests\TestCase;

/**
 * Multi-org 2.2 (#488): a compartment carries the organization of its locker
 * bank (ADR-0067 decisions 3, 7, 8 and 11).
 */
class CompartmentOrganizationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organizationB;

    private User $adminB;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        MQTT::shouldReceive('connection')->andReturn(new FakeMqttClient);

        $this->organizationB = Organization::query()->create(['name' => 'Stadtwerke', 'slug' => 'stadtwerke']);
        $this->adminB = User::factory()->create();
        app(OrganizationMembershipService::class)->addMember($this->organizationB, $this->adminB, null, OrganizationRole::Admin);
    }

    public function test_a_new_compartment_belongs_to_the_organization_of_its_bank(): void
    {
        $compartment = $this->compartmentOfB();

        $this->assertSame($this->organizationB->id, $compartment->refresh()->organization_id);
    }

    public function test_the_migration_backfills_compartments_from_their_bank(): void
    {
        $compartmentOfB = $this->compartmentOfB();
        $compartmentOfDefault = Compartment::factory()->create();
        $migration = require database_path('migrations/2026_12_21_000001_add_organization_id_to_compartments_table.php');
        // The grant migration depends on this column; roll it back first.
        $grantMigration = require database_path('migrations/2026_12_22_000001_add_organization_id_to_groups_and_grants.php');

        $grantMigration->down();
        $migration->down();
        $migration->up();
        $grantMigration->up();

        $this->assertDatabaseHas('compartments', ['id' => $compartmentOfB->id, 'organization_id' => $this->organizationB->id]);
        $this->assertDatabaseHas('compartments', ['id' => $compartmentOfDefault->id, 'organization_id' => $this->defaultOrganization()->id]);
    }

    public function test_the_database_refuses_a_compartment_of_another_organization_than_its_bank(): void
    {
        $bankOfB = LockerBank::factory()->create(['organization_id' => $this->organizationB->id]);

        try {
            Compartment::factory()->for($bankOfB)->create(['organization_id' => $this->defaultOrganization()->id]);
            $this->fail('The database stored a compartment of another organization than its bank.');
        } catch (QueryException $exception) {
            // PostgreSQL SQLSTATE 23503: foreign key violation.
            $this->assertSame('23503', $exception->getCode());
        }
    }

    public function test_an_organization_admin_cannot_configure_a_compartment_of_another_organization(): void
    {
        $compartmentOfDefault = Compartment::factory()->create();
        app(OrganizationContext::class)->set($this->organizationB);

        $this->assertFalse($this->adminB->can(Permission::LockerBankConfigure->value, $compartmentOfDefault));
    }

    public function test_the_organization_of_the_compartment_wins_over_the_context(): void
    {
        $compartmentOfB = $this->compartmentOfB();
        app(OrganizationContext::class)->set($this->defaultOrganization());

        $this->assertTrue($this->adminB->can(Permission::LockerBankConfigure->value, $compartmentOfB));
    }

    public function test_the_content_note_event_records_the_organization(): void
    {
        $compartment = $this->compartmentOfB();

        app(CompartmentService::class)->updateContentNote($this->installationAdmin(), $compartment, 'Drill');

        $this->assertSame($this->organizationB->id, $this->latestProperties(CompartmentContentNoteUpdated::class)['organizationId'] ?? null);
    }

    public function test_the_door_state_event_records_the_organization(): void
    {
        $compartment = $this->compartmentOfB(['number' => 1]);

        app(CompartmentSnapshotHandler::class)->handleMessage(
            "locker/{$compartment->locker_bank_id}/state/compartments",
            (string) json_encode([
                'message_id' => '33333333-3333-3333-3333-333333333333',
                'timestamp' => '2026-12-21T10:00:00Z',
                'compartments' => [['compartment_number' => 1, 'door_state' => 'open']],
            ]),
        );

        $this->assertSame($this->organizationB->id, $this->latestProperties(CompartmentDoorStateChanged::class)['organizationId'] ?? null);
    }

    public function test_the_opening_failed_event_records_the_organization(): void
    {
        $compartment = $this->compartmentOfB(['number' => 1]);
        $transactionId = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        event(new CompartmentOpeningRequested(
            lockerBankUuid: (string) $compartment->locker_bank_id,
            compartmentUuid: (string) $compartment->id,
            compartmentNumber: 1,
            commandId: $transactionId,
        ));

        app(CommandResponseReactor::class)->onCommandResponseReceived(new CommandResponseReceived(
            lockerBankUuid: (string) $compartment->locker_bank_id,
            transactionId: $transactionId,
            action: 'open_compartment',
            result: 'error',
            errorCode: 'TIMEOUT',
        ));

        $this->assertSame($this->organizationB->id, $this->latestProperties(CompartmentOpeningFailed::class)['organizationId'] ?? null);
    }

    public function test_replay_of_events_without_an_organization_keeps_the_rows(): void
    {
        $compartment = $this->compartmentOfB();
        app(CompartmentService::class)->updateContentNote($this->installationAdmin(), $compartment, 'Drill');

        $event = EloquentStoredEvent::query()->where('event_class', CompartmentContentNoteUpdated::class)->latest('id')->firstOrFail();
        $properties = $event->event_properties;
        unset($properties['organizationId']);
        $event->event_properties = $properties;
        $event->save();

        app(OrganizationContext::class)->set($this->defaultOrganization());
        Projectionist::replay(collect([app(CompartmentProjector::class)]));

        $compartment->refresh();
        $this->assertSame($this->organizationB->id, $compartment->organization_id);
        $this->assertSame('Drill', $compartment->content_note);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function compartmentOfB(array $attributes = []): Compartment
    {
        return Compartment::factory()
            ->for(LockerBank::factory()->create(['organization_id' => $this->organizationB->id]))
            ->create($attributes);
    }

    /**
     * @param  class-string  $eventClass
     * @return array<string, mixed>
     */
    private function latestProperties(string $eventClass): array
    {
        return EloquentStoredEvent::query()->where('event_class', $eventClass)->latest('id')->firstOrFail()->event_properties;
    }

    private function installationAdmin(): User
    {
        $admin = User::factory()->create();
        $admin->makeAdmin();

        return $admin;
    }

    private function defaultOrganization(): Organization
    {
        return Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
    }
}
