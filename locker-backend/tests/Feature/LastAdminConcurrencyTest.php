<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrganizationRole;
use App\Enums\Role;
use App\Models\Organization;
use App\Models\User;
use App\Services\LastAdminGuard;
use App\Services\OrganizationContext;
use App\Services\OrganizationMembershipService;
use App\Services\UserAdministrationService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\Support\RevokesPlatformAdmin;
use Tests\TestCase;

/**
 * The single-request last-admin guards are covered elsewhere. These tests cover
 * the interleaving that defeats a plain check-then-act: a second request that
 * removes the other administrator between our check and our commit.
 *
 * The competing request is replayed at the exact point where it matters — while
 * this request is acquiring the serialization lock. LastAdminLockContentionTest
 * checks that same lock on a second PostgreSQL connection.
 */
class LastAdminConcurrencyTest extends TestCase
{
    use RefreshDatabase;
    use RevokesPlatformAdmin;

    public function test_demotion_is_refused_when_the_other_admin_is_removed_concurrently(): void
    {
        [$actor, $target] = $this->twoAdmins();

        $this->whenLockAcquired(fn () => $this->revokePlatformAdmin($actor));

        $changed = app(UserAdministrationService::class)->changeRole($actor, $target, Role::User);

        $this->assertFalse($changed, 'The demotion should lose the race and be refused.');
        $this->assertTrue($target->fresh()->isPlatformAdmin());
        $this->assertGreaterThanOrEqual(1, User::adminRoleCount());
    }

    public function test_deletion_is_refused_when_the_other_admin_is_removed_concurrently(): void
    {
        [$actor, $other] = $this->twoAdmins();

        $this->whenLockAcquired(fn () => $this->revokePlatformAdmin($other));

        $deleted = app(UserAdministrationService::class)->deleteUser($actor, $actor);

        $this->assertFalse($deleted, 'The deletion should lose the race and be refused.');
        $this->assertNotNull(User::find($actor->id));
        $this->assertGreaterThanOrEqual(1, User::adminRoleCount());
    }

    /**
     * The rights are checked again under the lock: another request may have
     * changed the roles since the first check.
     */
    #[DataProvider('roleChangesBeforeADeletion')]
    public function test_deletion_is_refused_when_a_concurrent_role_change_takes_the_right(string $changed, OrganizationRole $role): void
    {
        config()->set('organizations.multi_organization', false);
        $organization = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
        app(OrganizationContext::class)->set($organization);
        $memberships = app(OrganizationMembershipService::class);
        User::factory()->create()->makeAdmin();
        $users = ['actor' => User::factory()->create(), 'target' => User::factory()->create()];
        $memberships->changeRole($organization, $users['actor'], OrganizationRole::Admin);
        $bystander = User::factory()->create();
        $this->assertTrue(app(UserAdministrationService::class)->canDeleteAccount($users['actor'], $users['target']));

        // The other request has its own model of the user.
        $this->whenLockAcquired(fn () => $memberships->changeRole($organization, User::query()->findOrFail($users[$changed]->id), $role));

        $this->assertThrows(
            fn () => app(UserAdministrationService::class)->deleteUsers($users['actor'], [$bystander, $users['target']]),
            AuthorizationException::class,
        );
        $this->assertModelExists($users['target']);
        $this->assertModelExists($bystander);
    }

    /**
     * @return iterable<string, array{0: string, 1: OrganizationRole}>
     */
    public static function roleChangesBeforeADeletion(): iterable
    {
        yield 'the target becomes an admin' => ['target', OrganizationRole::Admin];
        yield 'the actor loses the role' => ['actor', OrganizationRole::Member];
    }

    /**
     * A change of an organization role takes only these row locks, not the
     * lock of the guard.
     */
    public function test_a_deletion_locks_the_rows_of_the_actor_and_the_targets(): void
    {
        [$actor, $target] = $this->twoAdmins();
        $locks = [];
        DB::listen(function (QueryExecuted $query) use (&$locks): void {
            if (str_ends_with($query->sql, 'for no key update') && str_contains($query->sql, 'from "users"')) {
                $locks[] = $query->toRawSql();
            }
        });

        app(UserAdministrationService::class)->deleteUser($actor, $target);

        $this->assertCount(1, $locks);
        $this->assertStringContainsString("in ({$actor->id}, {$target->id})", $locks[0]);
    }

    public function test_bulk_deletion_is_all_or_nothing(): void
    {
        [$actor, $target] = $this->twoAdmins();

        $deleted = app(UserAdministrationService::class)->deleteUsers($actor, [$target, $actor]);

        $this->assertFalse($deleted, 'Deleting every admin should be refused as a whole.');
        $this->assertNotNull(User::find($target->id), 'The partially applied deletions must roll back.');
        $this->assertNotNull(User::find($actor->id));
        $this->assertSame(2, User::adminRoleCount());
    }

    public function test_a_losing_role_change_leaves_no_stored_events_behind(): void
    {
        [$actor, $target] = $this->twoAdmins();

        $before = $this->storedEventCount();

        $this->whenLockAcquired(fn () => $this->revokePlatformAdmin($actor));
        app(UserAdministrationService::class)->changeRole($actor, $target, Role::User);

        $this->assertSame($before, $this->storedEventCount(), 'A refused change must not persist a revocation event.');
    }

    public function test_a_non_conflicting_demotion_still_succeeds(): void
    {
        [$actor, $target] = $this->twoAdmins();

        $this->assertTrue(app(UserAdministrationService::class)->changeRole($actor, $target, Role::User));
        $this->assertFalse($target->fresh()->isPlatformAdmin());
        $this->assertSame(1, User::adminRoleCount());
    }

    /**
     * The minimum setup for a race: the actor and one other administrator, so
     * that removing both leaves none.
     *
     * @return array{User, User}
     */
    private function twoAdmins(): array
    {
        $users = [];

        for ($i = 0; $i < 2; $i++) {
            $user = User::factory()->create();
            $user->makeAdmin();
            $users[] = $user;
        }

        return $users;
    }

    /**
     * Stand in for a competing request that has already committed its own
     * admin removal by the time this request gets the lock.
     */
    private function whenLockAcquired(Closure $competingRequest): void
    {
        $this->app->instance(LastAdminGuard::class, new class($competingRequest) extends LastAdminGuard
        {
            public function __construct(private ?Closure $competingRequest) {}

            protected function acquireLock(): void
            {
                parent::acquireLock();

                $competingRequest = $this->competingRequest;
                $this->competingRequest = null;

                ($competingRequest)();
            }
        });
    }

    private function storedEventCount(): int
    {
        return EloquentStoredEvent::query()->count();
    }
}
