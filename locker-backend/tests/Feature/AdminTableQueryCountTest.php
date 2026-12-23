<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrganizationRole;
use App\Filament\Resources\AuditLogResource\Pages\ListAuditLog;
use App\Filament\Resources\GroupResource\Pages\EditGroup;
use App\Filament\Resources\GroupResource\RelationManagers\MembersRelationManager;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\AuditEvent;
use App\Models\Compartment;
use App\Models\Group;
use App\Models\Organization;
use App\Models\TermsDocument;
use App\Models\TermsDocumentVersion;
use App\Models\User;
use App\Models\UserTermsAcceptance;
use App\Services\GroupAccessService;
use App\Services\OrganizationMembershipService;
use App\StorableEvents\CompartmentAccessGranted;
use App\Support\Audit\AuditEventPresenter;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Admin tables must not issue a query per rendered row (#223): rendering more
 * rows has to cost the same number of queries.
 */
class AdminTableQueryCountTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_log_query_count_does_not_grow_with_rows(): void
    {
        $admin = User::factory()->create();
        $admin->makeAdmin();
        $this->actingAs($admin);

        $this->recordAccessGrantedEvents(2);
        $this->countQueries(fn () => Livewire::test(ListAuditLog::class));

        $few = $this->countQueries(fn () => Livewire::test(ListAuditLog::class));
        $this->recordAccessGrantedEvents(4);
        $many = $this->countQueries(fn () => Livewire::test(ListAuditLog::class));

        $this->assertSame($few, $many);
    }

    public function test_user_list_query_count_does_not_grow_with_rows(): void
    {
        $admin = User::factory()->create();
        $admin->makeAdmin();
        $this->actingAs($admin);

        $document = TermsDocument::query()->create(['name' => 'AGB']);
        $version = TermsDocumentVersion::query()->create([
            'terms_document_id' => $document->id,
            'version' => 1,
            'content' => '<p>Version 1</p>',
            'is_published' => true,
            'is_active' => true,
            'published_at' => now(),
        ]);

        $this->createUsersWithAcceptedTerms(2, $version);
        $this->countQueries(fn () => Livewire::test(ListUsers::class));

        $few = $this->countQueries(fn () => Livewire::test(ListUsers::class));
        $this->createUsersWithAcceptedTerms(4, $version);
        $many = $this->countQueries(fn () => Livewire::test(ListUsers::class));

        $this->assertSame($few, $many);
    }

    /**
     * #490: for an organization admin, the row actions check the account
     * rule of each user, and the Roles column shows the organization admin.
     * Both read the organizations and roles of the user.
     */
    public function test_user_list_query_count_does_not_grow_with_rows_for_an_organization_admin(): void
    {
        $organizationAdmin = User::factory()->withoutOrganization()->create();
        app(OrganizationMembershipService::class)->addMember(
            Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail(),
            $organizationAdmin,
            null,
            OrganizationRole::Admin,
        );
        $this->actingAs($organizationAdmin);
        Filament::setCurrentPanel('admin');
        Filament::setTenant(Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail());

        $this->createMembersAndOrganizationAdmins(1);
        $this->countQueries(fn () => Livewire::test(ListUsers::class));

        $few = $this->countQueries(fn () => Livewire::test(ListUsers::class));
        $this->createMembersAndOrganizationAdmins(2);
        $many = $this->countQueries(fn () => Livewire::test(ListUsers::class));

        $this->assertSame($few, $many);
    }

    /**
     * #490: the Remove action of each member checks the account rule. It
     * reads the organizations and roles of the member.
     */
    public function test_group_member_list_query_count_does_not_grow_with_rows_for_an_organization_admin(): void
    {
        $organization = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
        $organizationAdmin = User::factory()->withoutOrganization()->create();
        app(OrganizationMembershipService::class)->addMember($organization, $organizationAdmin, null, OrganizationRole::Admin);
        $installationAdmin = User::factory()->create();
        $installationAdmin->makeAdmin();
        $group = Group::factory()->create();
        $this->actingAs($organizationAdmin);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($organization);

        $render = fn () => Livewire::test(MembersRelationManager::class, [
            'ownerRecord' => $group,
            'pageClass' => EditGroup::class,
        ]);

        $this->addGroupMembers($group, 2, $installationAdmin);
        $this->countQueries($render);

        $few = $this->countQueries($render);
        $this->addGroupMembers($group, 4, $installationAdmin);
        $many = $this->countQueries($render);

        $this->assertSame($few, $many);
    }

    /**
     * Creates the given number of plain members and of organization admins
     * in the default organization.
     */
    private function createMembersAndOrganizationAdmins(int $each): void
    {
        $organization = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
        User::factory()->count($each)->create();

        foreach (User::factory()->count($each)->withoutOrganization()->create() as $user) {
            app(OrganizationMembershipService::class)->addMember($organization, $user, null, OrganizationRole::Admin);
        }
    }

    private function addGroupMembers(Group $group, int $count, User $actor): void
    {
        foreach (User::factory()->count($count)->create() as $user) {
            app(GroupAccessService::class)->addUser(group: $group, user: $user, actor: $actor);
        }
    }

    private function countQueries(callable $render): int
    {
        $this->app->forgetInstance(AuditEventPresenter::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $render();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function recordAccessGrantedEvents(int $count): void
    {
        foreach (range(1, $count) as $_) {
            AuditEvent::create([
                'aggregate_uuid' => (string) Str::uuid(),
                'aggregate_version' => 1,
                'event_version' => 1,
                'event_class' => CompartmentAccessGranted::class,
                'event_properties' => [
                    'userId' => User::factory()->create()->id,
                    'actorUserId' => User::factory()->create()->id,
                    'compartmentUuid' => (string) Compartment::factory()->create()->id,
                    'grantedAt' => now()->toIso8601String(),
                ],
                'meta_data' => [],
                'created_at' => now(),
            ]);
        }
    }

    private function createUsersWithAcceptedTerms(int $count, TermsDocumentVersion $version): void
    {
        foreach (User::factory()->count($count)->create() as $user) {
            UserTermsAcceptance::query()->create([
                'user_id' => $user->id,
                'terms_document_id' => $version->terms_document_id,
                'terms_document_version_id' => $version->id,
                'accepted_at' => now(),
            ]);
        }
    }
}
