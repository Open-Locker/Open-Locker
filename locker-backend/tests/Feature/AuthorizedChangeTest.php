<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrganizationRole;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Compartment;
use App\Models\Group;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Services\CompartmentAccessService;
use App\Services\GroupAccessService;
use App\Services\LockerProvisioningService;
use App\Services\OrganizationContext;
use App\Services\OrganizationMembershipService;
use App\Services\UserAdministrationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\Support\CreatesOrganizationRecords;
use Tests\Support\RevokesPlatformAdmin;
use Tests\TestCase;

/**
 * Every change that needs a right checks it under the lock (AuthorizedChange).
 * These tests replay a role change of another request at the moment of the
 * lock: after the page checked the rights, and before the service does.
 *
 * The other request runs on the same connection, so the tests do not show the
 * waiting of two real connections. LastAdminLockContentionTest does that for
 * the lock of LastAdminGuard.
 */
class AuthorizedChangeTest extends TestCase
{
    use CreatesOrganizationRecords;
    use RefreshDatabase;
    use RevokesPlatformAdmin;

    private Organization $organization;

    private User $target;

    private LockerBank $bank;

    private Compartment $granted;

    private Compartment $free;

    private Group $group;

    private Group $emptyGroup;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('organizations.multi_organization', true);
        $this->organization = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
        app(OrganizationContext::class)->set($this->organization);

        $setup = $this->recordsAdmin();
        $this->target = $this->memberIn($this->organization);
        $this->bank = LockerBank::factory()->create(['organization_id' => $this->organization->id]);
        $this->granted = Compartment::factory()->for($this->bank)->create();
        $this->free = Compartment::factory()->for($this->bank)->create();
        $this->group = Group::factory()->create(['organization_id' => $this->organization->id]);
        $this->emptyGroup = Group::factory()->create(['organization_id' => $this->organization->id]);
        app(CompartmentAccessService::class)->grantAccess($this->target, $this->granted, actor: $setup);
        app(GroupAccessService::class)->addUser($this->group, $this->target, actor: $setup);
        app(GroupAccessService::class)->grantCompartmentAccess($this->group, $this->granted, actor: $setup);
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function changesOfAnActorWhoLosesTheRole(): iterable
    {
        foreach ([
            'grant access', 'revoke access', 'create group', 'add to group', 'remove from group',
            'grant group access', 'revoke group access', 'archive group',
            'update profile', 'remove member', 'create member',
        ] as $change) {
            yield $change => [$change, OrganizationRole::Manager->value];
        }

        yield 'restart provisioning' => ['restart provisioning', OrganizationRole::Admin->value];

        foreach (['change role', 'change organization role', 'delete account'] as $change) {
            yield $change => [$change, Role::PlatformAdmin->value];
        }
    }

    #[DataProvider('changesOfAnActorWhoLosesTheRole')]
    public function test_a_change_is_refused_when_the_actor_loses_the_role_at_that_moment(string $change, string $role): void
    {
        $actor = $this->memberIn($this->organization);
        if ($role === Role::PlatformAdmin->value) {
            $actor->makeAdmin();
            $loseRole = fn () => $this->revokePlatformAdmin($this->otherModelOf($actor));
        } else {
            $this->giveRole($actor, OrganizationRole::from($role));
            $loseRole = fn () => $this->giveRole($actor, OrganizationRole::Member);
        }

        $this->assertRefusedAfter($loseRole, $change, $actor);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function changesOfATargetWhoBecomesAnAdmin(): iterable
    {
        foreach (['grant access', 'revoke access', 'add to group', 'remove from group', 'update profile', 'remove member'] as $change) {
            yield $change => [$change];
        }
    }

    #[DataProvider('changesOfATargetWhoBecomesAnAdmin')]
    public function test_a_manager_is_refused_when_the_target_becomes_an_admin_at_that_moment(string $change): void
    {
        $actor = $this->memberIn($this->organization);
        $this->giveRole($actor, OrganizationRole::Manager);

        $this->assertRefusedAfter(fn () => $this->giveRole($this->target, OrganizationRole::Admin), $change, $actor);
    }

    public function test_a_profile_change_is_refused_when_the_target_becomes_a_manager_at_that_moment(): void
    {
        $actor = $this->memberIn($this->organization);
        $this->giveRole($actor, OrganizationRole::Manager);

        $this->assertRefusedAfter(fn () => $this->giveRole($this->target, OrganizationRole::Manager), 'update profile', $actor);
    }

    /**
     * @param  callable(): void  $roleChange
     */
    private function assertRefusedAfter(callable $roleChange, string $change, User $actor): void
    {
        // The page checked the rights with these models, so their roles are cached.
        $this->assertTrue($actor->can(Permission::UsersManage->value, $this->organization));
        $this->assertFalse($this->target->isAdminAnywhere());
        $before = $this->savedState();
        $isChanged = false;
        DB::listen(function (QueryExecuted $query) use ($roleChange, &$isChanged): void {
            if (! $isChanged && str_ends_with($query->sql, 'for no key update')) {
                $isChanged = true;
                $roleChange();
            }
        });

        $this->assertThrows(fn () => $this->perform($change, $actor), AuthorizationException::class);

        $this->assertTrue($isChanged, 'The change takes no lock.');
        // The refusal also rolls back the replayed role change.
        $this->assertEquals($before, $this->savedState());
    }

    private function perform(string $change, User $actor): void
    {
        $access = app(CompartmentAccessService::class);
        $groups = app(GroupAccessService::class);
        $administration = app(UserAdministrationService::class);

        match ($change) {
            'grant access' => $access->grantAccess($this->target, $this->free, actor: $actor),
            'revoke access' => $access->revokeAccess($this->target, $this->granted, $actor),
            'create group' => $groups->createGroup('New', actor: $actor),
            'add to group' => $groups->addUser($this->emptyGroup, $this->target, actor: $actor),
            'remove from group' => $groups->removeUser($this->group, $this->target, $actor),
            'grant group access' => $groups->grantCompartmentAccess($this->group, $this->free, actor: $actor),
            'revoke group access' => $groups->revokeCompartmentAccess($this->group, $this->granted, $actor),
            'archive group' => $groups->archiveGroup($this->group, $actor),
            'update profile' => $administration->updateProfile($actor, $this->target, 'New', 'Name', 'new@example.com'),
            'remove member' => $administration->removeMembers($actor, $this->organization, [$this->target]),
            'create member' => $administration->createMember($this->newAccount(), $actor),
            'restart provisioning' => app(LockerProvisioningService::class)->restart($this->bank, $actor),
            'change role' => $administration->changeRole($actor, $this->target, Role::PlatformAdmin),
            'change organization role' => $administration->changeOrganizationRole($actor, $this->target, $this->organization, OrganizationRole::Admin),
            'delete account' => $administration->deleteUser($actor, $this->target),
        };
    }

    public function test_an_account_is_created_only_with_the_right_to_manage_users(): void
    {
        $administration = app(UserAdministrationService::class);

        $this->assertThrows(
            fn () => $administration->createMember($this->newAccount(), $this->memberIn($this->organization)),
            AuthorizationException::class,
        );
        $this->assertDatabaseMissing('users', ['email' => 'new@example.com']);

        // The first-admin command has no actor.
        $this->assertTrue($administration->createMember($this->newAccount())->isMemberOfOrganization($this->organization->id));
    }

    /**
     * updateProfile() reads the organizations of the account. A join locks the
     * account by its email, so it waits for an email change at the same moment
     * and does not join an account that no longer has the address.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_join_locks_the_account_that_it_finds(bool $hasActor): void
    {
        $account = User::factory()->withoutOrganization()->create();
        $actor = $hasActor ? $this->recordsAdmin() : null;
        $locks = [];
        DB::listen(function (QueryExecuted $query) use (&$locks): void {
            if (str_ends_with($query->sql, 'for no key update')) {
                $locks[] = $query->toRawSql();
            }
        });

        app(UserAdministrationService::class)->createMember([...$this->newAccount(), 'email' => $account->email], $actor);

        $this->assertStringContainsString("\"email\" = '{$account->email}'", implode("\n", $locks));
        if ($actor !== null) {
            // Both rows in one query, in the order of their ids.
            $this->assertStringContainsString("in ({$actor->id}, {$account->id}) order by \"id\"", $locks[0]);
        }
    }

    public function test_mail_leaves_after_the_commit(): void
    {
        $levels = [];
        Event::listen(function (NotificationSending $event) use (&$levels): void {
            $levels[] = DB::transactionLevel();
        });
        $outside = DB::transactionLevel();
        $actor = $this->recordsAdmin();
        $account = User::factory()->withoutOrganization()->create();

        app(UserAdministrationService::class)->updateProfile($actor, $this->target, 'New', 'Name', 'new@example.com');
        app(UserAdministrationService::class)->createMember([...$this->newAccount(), 'email' => $account->email], $actor);

        $this->assertCount(2, $levels, 'The verification email and the notice.');
        $this->assertSame([$outside], array_values(array_unique($levels)));
    }

    /**
     * @return array{email: string, first_name: string, last_name: string, password: string}
     */
    private function newAccount(): array
    {
        return ['email' => 'new@example.com', 'first_name' => 'New', 'last_name' => 'Person', 'password' => 'unused'];
    }

    /**
     * The other request has its own model, so the models of this one stay as they are.
     */
    private function giveRole(User $user, OrganizationRole $role): void
    {
        app(OrganizationMembershipService::class)->changeRole($this->organization, $this->otherModelOf($user), $role);
    }

    private function otherModelOf(User $user): User
    {
        return User::query()->findOrFail($user->id);
    }

    /**
     * @return array<string, mixed>
     */
    private function savedState(): array
    {
        return [
            'events' => EloquentStoredEvent::query()->count(),
            'users' => DB::table('users')->orderBy('id')->get(['id', 'email'])->all(),
        ];
    }
}
