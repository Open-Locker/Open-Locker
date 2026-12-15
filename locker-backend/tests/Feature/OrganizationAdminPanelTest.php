<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrganizationRole;
use App\Enums\Permission;
use App\Filament\Resources\LockerBankResource;
use App\Filament\Resources\LockerBankResource\Pages\CreateLockerBank;
use App\Filament\Resources\LockerBankResource\Pages\EditLockerBank;
use App\Filament\Resources\LockerBankResource\Pages\ListLockerBanks;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Services\LockerProvisioningService;
use App\Services\OrganizationMembershipService;
use Filament\Facades\Filament;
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
            ->assertRedirect(LockerBankResource::getUrl('index', tenant: $this->organizationB));
        $this->actingAs($this->adminB)
            ->get(LockerBankResource::getUrl('index', tenant: $this->organizationB))
            ->assertOk();
    }

    public function test_the_permission_follows_the_organization_of_the_bank(): void
    {
        $bankA = LockerBank::factory()->create();
        $bankB = LockerBank::factory()->create(['organization_id' => $this->organizationB->id]);

        $this->assertTrue($this->adminB->can(Permission::LockerBankConfigure->value, $bankB));
        $this->assertFalse($this->adminB->can(Permission::LockerBankConfigure->value, $bankA));
        $this->assertFalse($this->adminB->can(Permission::UsersManage->value, $bankB), 'Only locker bank permissions are scoped in the skeleton.');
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
}
