<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrganizationRole;
use App\Enums\Permission;
use App\Filament\Resources\CompartmentResource;
use App\Filament\Resources\LockerBankResource;
use App\Filament\Resources\LockerBankResource\Pages\CreateLockerBank;
use App\Filament\Resources\LockerBankResource\Pages\EditLockerBank;
use App\Filament\Resources\LockerBankResource\Pages\ListLockerBanks;
use App\Filament\Resources\LockerBankResource\RelationManagers\OpenRequestsRelationManager;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Models\Compartment;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Services\LockerProvisioningService;
use App\Services\OrganizationMembershipService;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PhpMqtt\Client\Facades\MQTT;
use Tests\Fakes\FakeMqttClient;
use Tests\TestCase;

/**
 * Walking skeleton part 3: an organization admin manages only the locker
 * banks of its own organization (ADR-0067 decisions 11, 16, 17).
 */
class OrganizationAdminPanelTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organizationA;

    private Organization $organizationB;

    private User $adminB;

    protected function setUp(): void
    {
        parent::setUp();

        MQTT::shouldReceive('connection')->andReturn(new FakeMqttClient);
        config()->set('organizations.multi_organization', true);
        Filament::setCurrentPanel('admin');

        $this->organizationA = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
        $this->organizationB = Organization::query()->create(['name' => 'Stadtwerke', 'slug' => 'stadtwerke']);
        $this->adminB = User::factory()->create();
        app(OrganizationMembershipService::class)->addMember($this->organizationB, $this->adminB, null, OrganizationRole::Admin);
    }

    public function test_an_organization_admin_can_enter_the_panel_but_a_plain_member_cannot(): void
    {
        $member = User::factory()->create();
        app(OrganizationMembershipService::class)->addMember($this->organizationB, $member);

        $this->assertTrue($this->adminB->canAccessPanel(Filament::getPanel('admin')));
        $this->assertFalse($member->canAccessPanel(Filament::getPanel('admin')));
    }

    public function test_the_switcher_lists_only_the_organizations_of_the_user(): void
    {
        $installationAdmin = User::factory()->create();
        $installationAdmin->makeAdmin();
        $panel = Filament::getPanel('admin');

        $this->assertSame([$this->organizationB->id], collect($this->adminB->getTenants($panel))->pluck('id')->all());
        $this->assertFalse($this->adminB->canAccessTenant($this->organizationA));
        $this->assertEqualsCanonicalizing(
            [$this->organizationA->id, $this->organizationB->id],
            collect($installationAdmin->getTenants($panel))->pluck('id')->all(),
        );
    }

    public function test_an_organization_admin_who_is_a_plain_member_elsewhere_lands_in_the_own_organization(): void
    {
        app(OrganizationMembershipService::class)->addMember($this->organizationA, $this->adminB);
        $panel = Filament::getPanel('admin');

        $this->assertSame([$this->organizationB->id], collect($this->adminB->getTenants($panel))->pluck('id')->all());
        $this->assertSame($this->organizationB->id, $this->adminB->getDefaultTenant($panel)?->getKey());

        $this->actingAs($this->adminB)
            ->get('/admin')
            ->assertRedirect('/admin/stadtwerke');
        $this->actingAs($this->adminB)
            ->get('/admin/stadtwerke')
            ->assertRedirect(CompartmentResource::getUrl('index', tenant: $this->organizationB));
        $this->actingAs($this->adminB)
            ->get(CompartmentResource::getUrl('index', tenant: $this->organizationB))
            ->assertOk();
    }

    public function test_the_permission_follows_the_organization_of_the_bank(): void
    {
        $bankA = LockerBank::factory()->create();
        $bankB = LockerBank::factory()->create(['organization_id' => $this->organizationB->id]);

        $this->assertTrue($this->adminB->can(Permission::LockerBankConfigure->value, $bankB));
        $this->assertFalse($this->adminB->can(Permission::LockerBankConfigure->value, $bankA));
        $this->assertTrue($this->adminB->can(Permission::UsersManage->value, $bankB));
        $this->assertFalse($this->adminB->can(Permission::UsersManage->value, $bankA));
    }

    public function test_an_organization_admin_sees_only_the_banks_of_the_organization(): void
    {
        $bankA = LockerBank::factory()->create(['name' => 'Bank of A']);
        $bankB = LockerBank::factory()->create(['name' => 'Bank of B', 'organization_id' => $this->organizationB->id]);
        $this->actingAs($this->adminB);
        Filament::setTenant($this->organizationB);

        Livewire::actingAs($this->adminB)
            ->test(ListLockerBanks::class)
            ->assertCanSeeTableRecords([$bankB])
            ->assertCanNotSeeTableRecords([$bankA]);
    }

    public function test_a_bank_of_another_organization_returns_not_found(): void
    {
        $bankA = LockerBank::factory()->create();

        $this->actingAs($this->adminB)
            ->get(LockerBankResource::getUrl('edit', ['record' => $bankA], tenant: $this->organizationB))
            ->assertNotFound();

        $this->actingAs($this->adminB)
            ->get(LockerBankResource::getUrl('index', tenant: $this->organizationA))
            ->assertNotFound();
    }

    public function test_a_bank_created_in_a_tenant_belongs_to_that_organization(): void
    {
        $this->actingAs($this->adminB);
        Filament::setTenant($this->organizationB);

        Livewire::actingAs($this->adminB)
            ->test(CreateLockerBank::class)
            ->fillForm(['name' => 'New bank of B'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame($this->organizationB->id, LockerBank::query()->where('name', 'New bank of B')->firstOrFail()->organization_id);
    }

    public function test_an_organization_admin_can_issue_a_token_only_for_own_banks(): void
    {
        $bankA = LockerBank::factory()->create();
        $bankB = LockerBank::factory()->create(['organization_id' => $this->organizationB->id]);

        $this->assertNotSame('', app(LockerProvisioningService::class)->restart($bankB, $this->adminB));

        $this->expectException(AuthorizationException::class);
        app(LockerProvisioningService::class)->restart($bankA, $this->adminB);
    }

    public function test_the_edit_page_of_an_own_bank_opens(): void
    {
        $bankB = LockerBank::factory()->create(['organization_id' => $this->organizationB->id]);
        $this->actingAs($this->adminB);
        Filament::setTenant($this->organizationB);

        Livewire::actingAs($this->adminB)
            ->test(EditLockerBank::class, ['record' => $bankB->getKey()])
            ->assertOk();
    }

    public function test_the_switcher_is_hidden_while_multi_organization_mode_is_off(): void
    {
        config()->set('organizations.multi_organization', false);

        $this->assertFalse(Filament::getPanel('admin')->hasTenantMenu());
    }

    /**
     * Panel URLs from before tenancy have no organization slug. A bookmark
     * or the legacy /{locale}/admin redirect must still reach the page.
     */
    public function test_an_old_panel_url_without_an_organization_opens_in_the_default_organization(): void
    {
        $installationAdmin = User::factory()->create();
        $installationAdmin->makeAdmin();

        $this->actingAs($installationAdmin)
            ->get('/admin/locker-banks?tableSearch=main')
            ->assertRedirect('/admin/default/locker-banks?tableSearch=main');

        $this->actingAs($installationAdmin)
            ->followingRedirects()
            ->get('/en/admin/locker-banks')
            ->assertOk();
    }

    /**
     * ADR-0067 decision 19: a user created in the panel joins the organization
     * of the current tenant, not the default organization.
     */
    public function test_a_user_created_in_a_tenant_joins_only_that_organization(): void
    {
        $installationAdmin = User::factory()->create();
        $installationAdmin->makeAdmin();
        $this->actingAs($installationAdmin);
        Filament::setTenant($this->organizationB);

        Livewire::test(CreateUser::class)
            ->fillForm(['first_name' => 'Lena', 'last_name' => 'Hoffmann', 'email' => 'lena@example.test'])
            ->call('create')
            ->assertHasNoFormErrors();

        $user = User::query()->where('email', 'lena@example.test')->sole();
        $this->assertSame([$this->organizationB->id], $user->organizations()->pluck('organizations.id')->all());
    }

    /**
     * ADR-0067 decision 17: pickers are scoped too. The compartment filter of
     * the open history lists only the compartments of the bank on the page.
     */
    public function test_the_open_history_filter_lists_only_compartments_of_the_bank(): void
    {
        $bankOfB = LockerBank::factory()->create(['organization_id' => $this->organizationB->id]);
        $ownCompartment = Compartment::factory()->for($bankOfB)->create();
        Compartment::factory()->for(LockerBank::factory()->create(['organization_id' => $this->organizationA->id]))->create();
        $this->actingAs($this->adminB);
        Filament::setTenant($this->organizationB);

        $relationManager = Livewire::test(OpenRequestsRelationManager::class, [
            'ownerRecord' => $bankOfB,
            'pageClass' => EditLockerBank::class,
        ])->instance();

        $compartmentSelect = collect($relationManager->getTableFiltersForm()->getFlatComponents())
            ->first(fn (mixed $component): bool => $component instanceof Select && str_contains($component->getStatePath(), 'compartment_id'));

        $this->assertInstanceOf(Select::class, $compartmentSelect);
        $this->assertSame([$ownCompartment->id], array_keys($compartmentSelect->getOptions()));
    }

    /**
     * The organization of a bank comes only from the tenant and the token
     * event (ADR-0067 decision 5). A changed form request must not move it.
     */
    public function test_saving_the_edit_form_never_moves_a_bank_to_another_organization(): void
    {
        $bankB = LockerBank::factory()->create(['organization_id' => $this->organizationB->id]);
        $this->actingAs($this->adminB);
        Filament::setTenant($this->organizationB);

        Livewire::actingAs($this->adminB)
            ->test(EditLockerBank::class, ['record' => $bankB->getKey()])
            ->set('data.organization_id', $this->organizationA->id)
            ->call('save');

        $this->assertSame($this->organizationB->id, (int) $bankB->fresh()?->organization_id);
    }

    public function test_a_record_of_another_organization_stays_not_found(): void
    {
        $bankOfA = LockerBank::factory()->create(['organization_id' => $this->organizationA->id]);

        $this->actingAs($this->adminB)
            ->get('/admin/stadtwerke/locker-banks/'.$bankOfA->getRouteKey().'/edit')
            ->assertNotFound();
    }
}
