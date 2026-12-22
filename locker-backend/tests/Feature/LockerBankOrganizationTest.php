<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrganizationRole;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Projectors\LockerBankProjector;
use App\Services\LockerProvisioningService;
use App\Services\OrganizationContext;
use App\Services\OrganizationMembershipService;
use App\StorableEvents\LockerProvisioningTokenIssued;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpMqtt\Client\Facades\MQTT;
use Spatie\EventSourcing\Facades\Projectionist;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\Fakes\FakeMqttClient;
use Tests\TestCase;

/**
 * Walking skeleton part 2: a locker bank belongs to one organization, and the
 * provisioning token event records it (ADR-0067 decisions 5, 7, 8).
 */
class LockerBankOrganizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        MQTT::shouldReceive('connection')->andReturn(new FakeMqttClient);
    }

    public function test_a_new_bank_without_an_organization_belongs_to_the_default_organization(): void
    {
        $bank = LockerBank::factory()->create();

        $this->assertSame($this->defaultOrganization()->id, $bank->organization_id);
    }

    public function test_the_migration_backfills_existing_banks_to_the_default_organization(): void
    {
        $bank = LockerBank::factory()->create();
        $migration = require database_path('migrations/2026_12_15_000002_add_organization_id_to_locker_banks_table.php');
        // The compartment and grant migrations depend on this column; roll them back first.
        $compartmentMigration = require database_path('migrations/2026_12_21_000001_add_organization_id_to_compartments_table.php');
        $grantMigration = require database_path('migrations/2026_12_22_000001_add_organization_id_to_groups_and_grants.php');

        $grantMigration->down();
        $compartmentMigration->down();
        $migration->down();
        $migration->up();
        $compartmentMigration->up();
        $grantMigration->up();

        $this->assertDatabaseHas('locker_banks', ['id' => $bank->id, 'organization_id' => $this->defaultOrganization()->id]);
    }

    public function test_the_token_event_records_the_organization_of_the_bank(): void
    {
        $organization = $this->organizationB();
        $bank = LockerBank::factory()->create(['organization_id' => $organization->id]);

        app(LockerProvisioningService::class)->restart($bank, $this->installationAdmin());

        $event = EloquentStoredEvent::query()->where('event_class', LockerProvisioningTokenIssued::class)->latest('id')->firstOrFail();
        $this->assertSame($organization->id, $event->event_properties['organizationId'] ?? null);
        $this->assertSame($organization->id, $bank->refresh()->organization_id, 'A new token never moves a bank.');
    }

    public function test_replay_writes_the_organization_from_the_event_and_ignores_the_context(): void
    {
        $organization = $this->organizationB();
        $bank = LockerBank::factory()->create(['organization_id' => $organization->id]);
        app(LockerProvisioningService::class)->restart($bank, $this->installationAdmin());

        $bank->forceFill(['organization_id' => $this->defaultOrganization()->id])->save();
        app(OrganizationContext::class)->set($this->defaultOrganization());
        Projectionist::replay(collect([app(LockerBankProjector::class)]));

        $this->assertSame($organization->id, $bank->refresh()->organization_id);
    }

    public function test_replay_of_an_old_token_event_keeps_the_default_organization(): void
    {
        $bank = LockerBank::factory()->create();
        app(LockerProvisioningService::class)->restart($bank, $this->installationAdmin());

        $event = EloquentStoredEvent::query()->where('event_class', LockerProvisioningTokenIssued::class)->latest('id')->firstOrFail();
        $properties = $event->event_properties;
        unset($properties['organizationId']);
        $event->event_properties = $properties;
        $event->save();

        Projectionist::replay(collect([app(LockerBankProjector::class)]));

        $this->assertSame($this->defaultOrganization()->id, $bank->refresh()->organization_id);
    }

    private function installationAdmin(): User
    {
        $admin = User::factory()->create();
        $admin->makeAdmin();

        return $admin;
    }

    private function organizationB(): Organization
    {
        $organization = Organization::query()->create(['name' => 'Stadtwerke', 'slug' => 'stadtwerke']);
        app(OrganizationMembershipService::class)->addMember($organization, User::factory()->create(), null, OrganizationRole::Admin);

        return $organization;
    }

    private function defaultOrganization(): Organization
    {
        return Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
    }
}
