<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\AuditLogResource;
use App\Filament\Resources\CompartmentResource;
use App\Filament\Resources\GroupResource;
use App\Filament\Resources\LockerBankResource;
use App\Filament\Resources\PrivacyPolicyVersionResource;
use App\Filament\Resources\TermsDocumentVersionResource;
use App\Filament\Resources\UserResource;
use App\Models\Compartment;
use App\Models\CompartmentOpenRequest;
use App\Models\Group;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Services\OrganizationMembershipService;
use Closure;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ADR-0067 decision 17: each admin panel resource of an organization-owned
 * model shows only the records of the tenant. This test covers every
 * resource of the panel, so a new resource fails here until it is scoped,
 * or listed as installation-wide with a reason.
 *
 * The relation managers of a compartment, a group and a locker bank list
 * rows of their owner record. The composite foreign keys keep these rows in
 * the organization of the owner. A user can be a member of several
 * organizations, so OrganizationPanelScopingTest covers the relation
 * managers of a user.
 */
class TenantScopedResourcesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Resources of installation-wide data, and the reason.
     *
     * @var array<class-string<resource>, string>
     */
    private const INSTALLATION_WIDE = [
        AuditLogResource::class => 'Only installation roles see the audit log (ADR-0067 decision 18).',
        PrivacyPolicyVersionResource::class => 'The privacy policy is installation-wide (system.configure).',
        TermsDocumentVersionResource::class => 'The terms are installation-wide (system.configure).',
    ];

    /**
     * How each relation manager stays in the tenant.
     *
     * - owner: the owner record is in the tenant, and the composite foreign
     *   keys keep the listed rows in the organization of the owner.
     * - tenant: the owner can be in several organizations, so the relation
     *   manager scopes its own query. OrganizationPanelScopingTest covers it.
     *
     * @var array<class-string, 'owner'|'tenant'>
     */
    private const RELATION_MANAGERS = [
        CompartmentResource\RelationManagers\UserAccessesRelationManager::class => 'owner',
        CompartmentResource\RelationManagers\GroupAccessesRelationManager::class => 'owner',
        GroupResource\RelationManagers\MembersRelationManager::class => 'owner',
        GroupResource\RelationManagers\CompartmentAccessesRelationManager::class => 'owner',
        LockerBankResource\RelationManagers\CompartmentsRelationManager::class => 'owner',
        LockerBankResource\RelationManagers\OpenRequestsRelationManager::class => 'owner',
        UserResource\RelationManagers\CompartmentAccessesRelationManager::class => 'tenant',
        UserResource\RelationManagers\GroupMembershipsRelationManager::class => 'tenant',
    ];

    private Organization $organizationA;

    private Organization $organizationB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizationA = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
        $this->organizationB = Organization::query()->create(['name' => 'Stadtwerke', 'slug' => 'stadtwerke']);
        $installationAdmin = User::factory()->create();
        $installationAdmin->makeAdmin();
        $this->actingAs($installationAdmin);
        Filament::setCurrentPanel('admin');
    }

    public function test_every_resource_of_an_organization_owned_model_shows_only_records_of_the_tenant(): void
    {
        $resources = Filament::getPanel('admin')->getResources();
        $this->assertNotEmpty($resources);

        foreach ($resources as $resource) {
            if (array_key_exists($resource, self::INSTALLATION_WIDE)) {
                continue;
            }

            $model = $resource::getModel();
            $factory = $this->recordFactories()[$model] ?? null;
            $this->assertNotNull($factory, "$resource shows $model. Scope it to the tenant and add a record factory to this test, or list it as installation-wide with a reason.");

            $recordOfA = $factory($this->organizationA);
            $recordOfB = $factory($this->organizationB);
            Filament::setTenant($this->organizationB);

            $keys = $resource::getEloquentQuery()
                ->pluck((new $model)->getQualifiedKeyName())
                ->map(fn (mixed $key): string => (string) $key)
                ->all();

            $this->assertContains((string) $recordOfB->getKey(), $keys, "$resource hides a record of the tenant.");
            $this->assertNotContains((string) $recordOfA->getKey(), $keys, "$resource shows a record of another organization.");
        }
    }

    /**
     * A new relation manager fails here until it is classified above. A
     * generic data check would need fixtures for each relation and owner, so
     * the tenant-scoped ones have their own tests instead.
     */
    public function test_every_relation_manager_has_a_scoping_rule(): void
    {
        $found = [];

        foreach (Filament::getPanel('admin')->getResources() as $resource) {
            foreach ($resource::getRelations() as $relationManager) {
                $this->assertIsString($relationManager, "$resource has a relation group. Classify its relation managers.");
                $this->assertArrayHasKey($relationManager, self::RELATION_MANAGERS, "$relationManager has no scoping rule in this test.");
                $this->assertArrayNotHasKey($resource, self::INSTALLATION_WIDE, "$resource is installation-wide but has a relation manager.");
                $found[] = $relationManager;
            }
        }

        $this->assertEqualsCanonicalizing(array_keys(self::RELATION_MANAGERS), $found, 'The list names a relation manager that no resource has.');
    }

    /**
     * A resource on the installation-wide list must not show a model with an
     * organization column. Such a model needs scoping instead.
     */
    public function test_installation_wide_resources_show_no_model_with_an_organization(): void
    {
        foreach (array_keys(self::INSTALLATION_WIDE) as $resource) {
            $model = $resource::getModel();
            $table = (new $model)->getTable();

            $this->assertFalse(Schema::hasColumn($table, 'organization_id'), "$resource shows $table, which has an organization.");
        }
    }

    /**
     * One record of the model in the given organization, for each model that
     * a scoped resource shows.
     *
     * @return array<class-string<Model>, Closure(Organization): Model>
     */
    private function recordFactories(): array
    {
        $compartmentIn = fn (Organization $organization): Compartment => Compartment::factory()
            ->for(LockerBank::factory()->create(['organization_id' => $organization->id]))
            ->create();

        return [
            LockerBank::class => fn (Organization $organization): Model => LockerBank::factory()->create(['organization_id' => $organization->id]),
            Compartment::class => $compartmentIn,
            Group::class => fn (Organization $organization): Model => Group::factory()->create(['organization_id' => $organization->id]),
            User::class => function (Organization $organization): Model {
                $user = User::factory()->withoutOrganization()->create();
                app(OrganizationMembershipService::class)->addMember($organization, $user);

                return $user;
            },
            CompartmentOpenRequest::class => fn (Organization $organization): Model => CompartmentOpenRequest::query()->create([
                'command_id' => (string) Str::uuid(),
                'compartment_id' => $compartmentIn($organization)->id,
                'authorization_type' => 'admin',
                'status' => 'requested',
                'requested_at' => now(),
            ]),
        ];
    }
}
