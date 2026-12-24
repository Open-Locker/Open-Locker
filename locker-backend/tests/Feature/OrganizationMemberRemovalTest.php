<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrganizationRole;
use App\Enums\Role;
use App\Exceptions\OrganizationMismatchException;
use App\Models\Compartment;
use App\Models\Group;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Services\CompartmentAccessService;
use App\Services\GroupAccessService;
use App\Services\OrganizationMembershipService;
use App\Services\UserAdministrationService;
use App\StorableEvents\CompartmentAccessRevoked;
use App\StorableEvents\UserOrganizationRoleChanged;
use App\StorableEvents\UserRemovedFromGroup;
use App\StorableEvents\UserRemovedFromOrganization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\TestCase;

/**
 * #486 and #487: the organization admin role, the removal of a member, and
 * the organization without an admin (ADR-0067 decisions 4, 9, 13 and 20).
 * OrganizationAuthorizationMatrixTest covers who may do it.
 */
class OrganizationMemberRemovalTest extends TestCase
{
    use RefreshDatabase;

    private Organization $library;

    private Organization $club;

    private User $platformAdmin;

    private User $clubAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('organizations.multi_organization', true);
        $this->library = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
        $this->club = Organization::query()->create(['name' => 'Sportverein', 'slug' => 'sportverein']);
        $this->platformAdmin = User::factory()->withoutOrganization()->create();
        $this->platformAdmin->makeAdmin();
        $this->clubAdmin = $this->userIn([$this->club], OrganizationRole::Admin);
    }

    public function test_a_removal_takes_only_the_access_in_this_organization(): void
    {
        [$member, $colleague] = [$this->userIn([$this->library, $this->club]), $this->userIn([$this->library, $this->club])];
        $clubCompartment = $this->compartmentIn($this->club);
        $clubGroupCompartment = $this->compartmentIn($this->club);
        $libraryCompartment = $this->compartmentIn($this->library);
        $libraryGroupCompartment = $this->compartmentIn($this->library);
        $clubGroup = $this->groupWith($this->club, $clubGroupCompartment, [$member, $colleague]);
        $libraryGroup = $this->groupWith($this->library, $libraryGroupCompartment, [$member, $colleague]);
        foreach ([$member, $colleague] as $user) {
            $this->access()->grantAccess($user, $clubCompartment, actor: $this->platformAdmin);
            $this->access()->grantAccess($user, $libraryCompartment, actor: $this->platformAdmin);
        }
        $rowsOfOthers = $this->accessRows($member, sameUser: false);

        $this->administration()->removeMembers($this->platformAdmin, $this->club, [$member]);

        $this->assertFalse($member->isMemberOfOrganization($this->club->id));
        $this->assertFalse($this->access()->hasActiveAccess($member, $clubCompartment));
        $this->assertFalse($this->access()->hasActiveAccess($member, $clubGroupCompartment));
        $this->assertDatabaseMissing('user_group_compartment_accesses', ['user_id' => $member->id, 'compartment_id' => $clubGroupCompartment->id]);
        $this->assertFalse($clubGroup->activeMembers()->whereKey($member->id)->exists());

        $this->assertTrue($member->isMemberOfOrganization($this->library->id));
        $this->assertTrue($this->access()->hasActiveDirectAccess($member, $libraryCompartment));
        $this->assertTrue($this->access()->hasActiveGroupAccess($member, $libraryGroupCompartment));
        $this->assertTrue($libraryGroup->activeMembers()->whereKey($member->id)->exists());
        $this->assertSame($rowsOfOthers, $this->accessRows($member, sameUser: false), 'The access of other people must stay the same.');

        // One revoke, one group removal, then the removal, each with the actor.
        $events = EloquentStoredEvent::query()
            ->whereIn('event_class', [CompartmentAccessRevoked::class, UserRemovedFromGroup::class, UserRemovedFromOrganization::class])
            ->orderBy('id')
            ->get();
        $this->assertSame([CompartmentAccessRevoked::class, UserRemovedFromGroup::class, UserRemovedFromOrganization::class], $events->pluck('event_class')->all());
        $this->assertSame([$this->platformAdmin->id], $events->pluck('event_properties.actorUserId')->unique()->values()->all());
        $this->assertSame([$this->club->id], $events->pluck('event_properties.organizationId')->unique()->values()->all());
    }

    public function test_the_old_access_does_not_come_back_when_the_person_joins_again(): void
    {
        $member = $this->userIn([$this->club]);
        $compartment = $this->compartmentIn($this->club);
        $groupCompartment = $this->compartmentIn($this->club);
        $this->groupWith($this->club, $groupCompartment, [$member]);
        $this->access()->grantAccess($member, $compartment, actor: $this->platformAdmin);

        $this->administration()->removeMembers($this->platformAdmin, $this->club, [$member]);
        app(OrganizationMembershipService::class)->addMember($this->club, $member);

        $this->assertTrue($member->isMemberOfOrganization($this->club->id));
        $this->assertFalse($this->access()->hasActiveAccess($member, $compartment));
        $this->assertFalse($this->access()->hasActiveAccess($member, $groupCompartment));
    }

    public function test_a_removal_that_fails_changes_nothing(): void
    {
        [$first, $second] = [$this->userIn([$this->club]), $this->userIn([$this->club])];
        $compartment = $this->compartmentIn($this->club);
        $this->access()->grantAccess($first, $compartment, actor: $this->platformAdmin);
        $before = [$this->accessRows($first), $this->membershipRows(), EloquentStoredEvent::query()->count()];

        // The removal of the second person fails after the first one is done.
        $removals = 0;
        Event::listen('eloquent.created: '.EloquentStoredEvent::class, function (EloquentStoredEvent $event) use (&$removals): void {
            if ($event->event_class === UserRemovedFromOrganization::class && ++$removals === 2) {
                throw new RuntimeException('The database went away.');
            }
        });

        $this->assertThrows(fn () => $this->administration()->removeMembers($this->platformAdmin, $this->club, [$first, $second]), RuntimeException::class);

        $this->assertSame(2, $removals);
        $this->assertSame($before, [$this->accessRows($first), $this->membershipRows(), EloquentStoredEvent::query()->count()]);
    }

    public function test_a_removal_of_a_person_who_is_not_a_member_records_nothing(): void
    {
        $stranger = $this->userIn([$this->library]);
        $before = EloquentStoredEvent::query()->count();

        $this->administration()->removeMembers($this->platformAdmin, $this->club, [$stranger]);

        $this->assertSame($before, EloquentStoredEvent::query()->count());
        $this->assertTrue($stranger->isMemberOfOrganization($this->library->id));
    }

    public function test_a_platform_admin_gives_and_takes_the_organization_admin_role(): void
    {
        $member = $this->userIn([$this->library, $this->club]);

        $this->administration()->changeOrganizationRole($this->platformAdmin, $member, $this->club, OrganizationRole::Admin);
        $this->assertTrue($member->isAdminOfOrganization($this->club->id));
        $this->assertFalse($member->isAdminOfOrganization($this->library->id));

        $this->administration()->changeOrganizationRole($this->platformAdmin, $member, $this->club, OrganizationRole::Member);
        $this->assertFalse($member->isAdminAnywhere());

        $events = EloquentStoredEvent::query()->where('event_class', UserOrganizationRoleChanged::class)->orderBy('id')->get();
        $this->assertSame(['admin', 'member'], $events->pluck('event_properties.role')->all());
        $this->assertSame([$this->platformAdmin->id, $this->platformAdmin->id], $events->pluck('event_properties.actorUserId')->all());
    }

    public function test_only_a_member_can_get_the_organization_admin_role(): void
    {
        $stranger = $this->userIn([$this->library]);

        $this->expectException(OrganizationMismatchException::class);

        $this->administration()->changeOrganizationRole($this->platformAdmin, $stranger, $this->club, OrganizationRole::Admin);
    }

    public function test_an_organization_admin_gives_and_takes_no_organization_role(): void
    {
        $member = $this->userIn([$this->club]);
        $otherAdmin = $this->userIn([$this->club], OrganizationRole::Admin);

        foreach ([[$member, OrganizationRole::Admin], [$otherAdmin, OrganizationRole::Member]] as [$target, $role]) {
            $this->assertThrows(
                fn () => $this->administration()->changeOrganizationRole($this->clubAdmin, $target, $this->club, $role),
                AuthorizationException::class,
            );
        }

        $this->assertFalse($member->fresh()?->isAdminAnywhere());
        $this->assertTrue($otherAdmin->fresh()?->isAdminOfOrganization($this->club->id));
    }

    /**
     * The user memoizes the rights. A demotion can commit after the first
     * check, so the service reads them again when it holds the rows.
     */
    public function test_a_platform_admin_who_just_lost_the_role_changes_nothing(): void
    {
        $actor = User::factory()->withoutOrganization()->create();
        $actor->makeAdmin();
        $member = $this->userIn([$this->club]);
        $actor->load(['userRoles', 'organizations']);
        $this->assertTrue($this->administration()->canManageOrganizationRoles($actor, $this->club));
        $this->administration()->changeRole($this->platformAdmin, User::query()->findOrFail($actor->id), Role::User);

        foreach ([
            'role change' => fn () => $this->administration()->changeOrganizationRole($actor, $member, $this->club, OrganizationRole::Admin),
            'removal' => fn () => $this->administration()->removeMembers($actor, $this->club, [$member]),
        ] as $change) {
            $this->assertThrows($change, AuthorizationException::class);
        }

        $this->assertTrue($member->fresh()?->isMemberOfOrganization($this->club->id));
        $this->assertFalse($member->fresh()?->isAdminAnywhere());
    }

    /**
     * ADR-0067 decision 13: an organization may have no admin. Platform
     * admins still manage it.
     */
    public function test_the_last_admin_of_an_organization_can_go(): void
    {
        $this->administration()->changeOrganizationRole($this->platformAdmin, $this->clubAdmin, $this->club, OrganizationRole::Member);
        $this->assertSame([], $this->club->members()->wherePivot('role', 'admin')->pluck('users.id')->all());

        foreach ([
            'removal' => fn (User $admin) => $this->administration()->removeMembers($this->platformAdmin, $this->club, [$admin]),
            'deletion' => fn (User $admin) => $this->administration()->deleteUser($this->platformAdmin, $admin),
        ] as $path => $change) {
            $admin = $this->userIn([$this->club], OrganizationRole::Admin);
            $change($admin);
            $this->assertFalse($this->club->members()->whereKey($admin->id)->exists(), $path);
        }

        $this->administration()->changeOrganizationRole($this->platformAdmin, $this->clubAdmin, $this->club, OrganizationRole::Admin);
        $this->assertTrue($this->clubAdmin->isAdminOfOrganization($this->club->id));
    }

    public function test_the_warning_names_only_an_organization_that_loses_its_last_admin(): void
    {
        app(OrganizationMembershipService::class)->addMember($this->library, $this->clubAdmin, null, OrganizationRole::Admin);
        $second = $this->userIn([$this->club], OrganizationRole::Admin);
        $member = $this->userIn([$this->club]);
        $names = fn (array $users, ?Organization $only = null): array => $this->administration()->organizationsLeftWithoutAdmin($users, $only);

        // A deletion reaches every organization, a removal only one.
        $this->assertSame([$this->library->name], $names([$this->clubAdmin]));
        $this->assertSame([], $names([$this->clubAdmin], $this->club));
        $this->assertEqualsCanonicalizing([$this->library->name, 'Sportverein'], $names([$this->clubAdmin, $second]));
        $this->assertSame(['Sportverein'], $names([$this->clubAdmin, $second], $this->club));
        $this->assertSame([], $names([$member]));
    }

    public function test_the_deletion_of_one_person_keeps_the_access_of_others(): void
    {
        [$member, $colleague] = [$this->userIn([$this->club]), $this->userIn([$this->club])];
        $compartment = $this->compartmentIn($this->club);
        $this->groupWith($this->club, $this->compartmentIn($this->club), [$member, $colleague]);
        foreach ([$member, $colleague] as $user) {
            $this->access()->grantAccess($user, $compartment, actor: $this->platformAdmin);
        }
        $before = $this->accessRows($member, sameUser: false);

        $this->administration()->deleteUser($this->platformAdmin, $member);

        $this->assertSame($before, $this->accessRows($member, sameUser: false));
    }

    public function test_a_replay_gives_the_same_rows(): void
    {
        [$removed, $rejoined, $colleague] = [$this->userIn([$this->library, $this->club]), $this->userIn([$this->club]), $this->userIn([$this->club])];
        $compartment = $this->compartmentIn($this->club);
        $this->groupWith($this->club, $this->compartmentIn($this->club), [$removed, $rejoined, $colleague]);
        foreach ([$removed, $rejoined, $colleague] as $user) {
            $this->access()->grantAccess($user, $compartment, actor: $this->platformAdmin);
        }
        $this->administration()->changeOrganizationRole($this->platformAdmin, $colleague, $this->club, OrganizationRole::Admin);
        $this->administration()->removeMembers($this->platformAdmin, $this->club, [$removed, $rejoined, $this->clubAdmin]);
        app(OrganizationMembershipService::class)->addMember($this->club, $rejoined, $this->platformAdmin->id);
        $rows = fn (): array => [$this->membershipRows(), $this->accessRows($removed), $this->accessRows($removed, sameUser: false)];
        $before = $rows();

        $this->artisan('event-sourcing:replay', ['--force' => true])->assertSuccessful();

        $this->assertSame($before, $rows());
    }

    /**
     * The grants and groups of the user, or those of everybody else.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function accessRows(User $user, bool $sameUser = true): array
    {
        $rows = [];
        foreach (['compartment_accesses', 'group_user', 'user_group_compartment_accesses'] as $table) {
            $rows[$table] = DB::table($table)
                ->where('user_id', $sameUser ? '=' : '!=', $user->id)
                ->orderBy('user_id')
                ->get()
                // A replay writes these again.
                ->map(fn (object $row): array => array_diff_key((array) $row, ['id' => 0, 'created_at' => 0, 'updated_at' => 0]))
                ->sortBy(fn (array $row): string => (string) json_encode($row))
                ->values()
                ->all();
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function membershipRows(): array
    {
        return array_values(DB::table('organization_user')
            ->orderBy('organization_id')
            ->orderBy('user_id')
            ->get(['organization_id', 'user_id', 'added_by_user_id', 'joined_at', 'role'])
            ->map(fn (object $row): array => (array) $row)
            ->all());
    }

    /**
     * @param  list<Organization>  $organizations
     */
    private function userIn(array $organizations, OrganizationRole $role = OrganizationRole::Member): User
    {
        $user = User::factory()->withoutOrganization()->create();

        foreach ($organizations as $organization) {
            app(OrganizationMembershipService::class)->addMember($organization, $user, null, $role);
        }

        return $user;
    }

    private function compartmentIn(Organization $organization): Compartment
    {
        return Compartment::factory()->for(LockerBank::factory()->create(['organization_id' => $organization->id]))->create();
    }

    /**
     * @param  list<User>  $members
     */
    private function groupWith(Organization $organization, Compartment $compartment, array $members): Group
    {
        $groups = app(GroupAccessService::class);
        $group = Group::query()->findOrFail($groups->createGroup('Team', actor: $this->platformAdmin, organization: $organization)->id);
        $groups->grantCompartmentAccess($group, $compartment, actor: $this->platformAdmin);

        foreach ($members as $member) {
            $groups->addUser($group, $member, actor: $this->platformAdmin);
        }

        return $group;
    }

    private function access(): CompartmentAccessService
    {
        return app(CompartmentAccessService::class);
    }

    private function administration(): UserAdministrationService
    {
        return app(UserAdministrationService::class);
    }
}
