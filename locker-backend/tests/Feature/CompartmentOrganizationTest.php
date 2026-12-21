<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrganizationRole;
use App\Enums\Permission;
use App\Models\Compartment;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Services\OrganizationContext;
use App\Services\OrganizationMembershipService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PhpMqtt\Client\Facades\MQTT;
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

        $migration->down();
        $migration->up();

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
