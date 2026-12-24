<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrganizationRole;
use App\Models\Organization;
use App\Models\User;
use App\Projectors\OrganizationMembershipProjector;
use App\StorableEvents\UserAddedToOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\EventSourcing\Facades\Projectionist;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\TestCase;

/**
 * Walking skeleton part 1: a platform operator makes a second organization and
 * names its admin (ADR-0067 decision 9: roles are stored per organization).
 */
class OrganizationCreateCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_refuses_to_run_while_multi_organization_mode_is_off(): void
    {
        config()->set('organizations.multi_organization', false);
        User::factory()->create(['email' => 'admin-b@example.com']);

        $this->artisan('organizations:create', ['name' => 'Stadtwerke', '--admin' => 'admin-b@example.com'])
            ->assertFailed();

        $this->assertSame(1, Organization::query()->count());
    }

    public function test_it_creates_an_organization_and_makes_the_user_its_admin(): void
    {
        config()->set('organizations.multi_organization', true);
        $user = User::factory()->create(['email' => 'admin-b@example.com']);

        $this->artisan('organizations:create', [
            'name' => 'Stadtwerke Hameln',
            '--slug' => 'stadtwerke',
            '--admin' => 'Admin-B@example.com',
        ])->assertSuccessful();

        $organization = Organization::query()->where('slug', 'stadtwerke')->firstOrFail();
        $this->assertSame('Stadtwerke Hameln', $organization->name);
        $this->assertDatabaseHas('organization_user', [
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'role' => OrganizationRole::Admin->value,
        ]);
        $this->assertTrue($user->isAdminOfOrganization($organization->id));
        $this->assertFalse($user->isPlatformAdmin(), 'An organization admin does not become an installation admin.');
    }

    public function test_it_fails_for_an_unknown_admin_email_and_creates_nothing(): void
    {
        config()->set('organizations.multi_organization', true);

        $this->artisan('organizations:create', ['name' => 'Stadtwerke', '--admin' => 'nobody@example.com'])
            ->assertFailed();

        $this->assertSame(1, Organization::query()->count());
    }

    public function test_it_fails_for_a_slug_that_is_already_used(): void
    {
        config()->set('organizations.multi_organization', true);
        User::factory()->create(['email' => 'admin-b@example.com']);

        $this->artisan('organizations:create', ['name' => 'Copy', '--slug' => Organization::DEFAULT_SLUG, '--admin' => 'admin-b@example.com'])
            ->assertFailed();

        $this->assertSame(1, Organization::query()->count());
    }

    /**
     * The admin panel serves /admin/{slug}. A slug equal to a panel page, such
     * as /admin/login, would open that page instead of the organization.
     */
    #[DataProvider('panelRouteSlugs')]
    public function test_it_rejects_a_slug_that_a_panel_page_uses(string $slug): void
    {
        config()->set('organizations.multi_organization', true);
        User::factory()->create(['email' => 'admin-b@example.com']);

        $this->artisan('organizations:create', ['name' => 'Copy', '--slug' => $slug, '--admin' => 'admin-b@example.com'])
            ->assertFailed();

        $this->assertSame(1, Organization::query()->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function panelRouteSlugs(): array
    {
        return [
            'login' => ['login'],
            'logout' => ['logout'],
            'profile' => ['profile'],
            'password reset' => ['password-reset'],
            'email verification' => ['email-verification'],
        ];
    }

    public function test_replay_restores_roles_and_reads_old_events_as_members(): void
    {
        config()->set('organizations.multi_organization', true);
        $admin = User::factory()->create(['email' => 'admin-b@example.com']);
        $this->artisan('organizations:create', ['name' => 'Stadtwerke', '--slug' => 'stadtwerke', '--admin' => 'admin-b@example.com'])
            ->assertSuccessful();
        $organization = Organization::query()->where('slug', 'stadtwerke')->firstOrFail();

        // An event stored before memberships had a role.
        $member = User::factory()->create();
        $legacy = EloquentStoredEvent::query()->where('event_class', UserAddedToOrganization::class)->firstOrFail()->replicate();
        $legacy->aggregate_uuid = null;
        $legacy->aggregate_version = null;
        $legacy->created_at = now();
        $legacy->event_properties = [
            'organizationId' => $organization->id,
            'userId' => $member->id,
            'actorUserId' => null,
            'joinedAt' => now()->toIso8601String(),
        ];
        $legacy->save();

        DB::table('organization_user')->delete();
        Projectionist::replay(collect([app(OrganizationMembershipProjector::class)]));

        $this->assertDatabaseHas('organization_user', ['organization_id' => $organization->id, 'user_id' => $admin->id, 'role' => 'admin']);
        $this->assertDatabaseHas('organization_user', ['organization_id' => $organization->id, 'user_id' => $member->id, 'role' => 'member']);
    }
}
