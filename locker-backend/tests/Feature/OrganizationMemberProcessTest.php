<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrganizationRole;
use App\Models\Compartment;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Services\CompartmentAccessService;
use App\Services\OrganizationMembershipService;
use Closure;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The removal of a member (ADR-0067 decision 4) with two real processes, each
 * with its own database connection. Both start while this test holds a user
 * row that they need. The test releases it when both wait, so they run at the
 * same moment.
 *
 * The other processes see only committed data. Thus the test does not use
 * RefreshDatabase and deletes its rows itself.
 */
class OrganizationMemberProcessTest extends TestCase
{
    private Organization $club;

    /** @var list<int> */
    private array $userIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->deleteRows();
        $this->club = Organization::query()->create(['name' => 'Sportverein', 'slug' => 'sportverein-processes']);
    }

    protected function tearDown(): void
    {
        $this->deleteRows();

        parent::tearDown();
    }

    public function test_two_admins_who_remove_each_other_do_not_wait_for_ever(): void
    {
        [$first, $second] = [$this->platformAdmin(), $this->platformAdmin()];
        foreach ([$first, $second] as $user) {
            app(OrganizationMembershipService::class)->addMember($this->club, $user);
            $compartment = $this->compartment();
            app(CompartmentAccessService::class)->grantAccess($user, $compartment, actor: $first);
        }

        $results = $this->runTogether(
            // The first row of both: each process locks the rows by id.
            fn () => User::query()->whereKey(min($first->id, $second->id))->lockForUpdate()->get(),
            ['remove', $first->id, $this->club->id, $second->id],
            ['remove', $second->id, $this->club->id, $first->id],
        );

        $this->assertSame(['done', 'done'], $results);
        $this->assertSame(0, $this->club->members()->count());
    }

    /**
     * A grant at the moment of the removal is refused or revoked. It must not
     * wait in the table until the person joins again.
     */
    public function test_a_grant_at_the_moment_of_a_removal_does_not_stay_active(): void
    {
        $actor = $this->platformAdmin();
        $member = $this->clubUser(OrganizationRole::Member);
        $compartment = $this->compartment();
        $lockMember = fn () => User::query()->whereKey($member->id)->lockForUpdate()->get();
        $grant = ['grant', $actor->id, $this->club->id, $member->id, $compartment->id];
        $removal = ['remove', $actor->id, $this->club->id, $member->id];

        foreach ([[$grant, $removal], [$removal, $grant]] as $order) {
            app(OrganizationMembershipService::class)->addMember($this->club, $member);

            $results = $this->runTogether($lockMember, ...$order);

            $this->assertContains($results, [['done', 'done'], ['done', 'refused'], ['refused', 'done']]);
            $this->assertFalse($member->isMemberOfOrganization($this->club->id));
            $this->assertSame(0, DB::table('compartment_accesses')->where('user_id', $member->id)->whereNull('revoked_at')->count());
        }
    }

    /**
     * @param  list<int|string>  ...$changes
     * @return list<string>
     */
    private function runTogether(Closure $takeLock, array ...$changes): array
    {
        $processes = [];

        DB::transaction(function () use ($takeLock, $changes, &$processes): void {
            $takeLock();

            foreach ($changes as $index => $arguments) {
                $process = new Process([PHP_BINARY, base_path('tests/Support/member-change-process.php'), ...array_map('strval', $arguments)], timeout: 30);
                $process->start();
                $processes[] = $process;
                $this->waitForBlockedProcesses($index + 1);
            }
        });

        return array_map(function (Process $process): string {
            $process->wait();

            return trim($process->getOutput());
        }, $processes);
    }

    private function waitForBlockedProcesses(int $count): void
    {
        $deadline = microtime(true) + 10;

        do {
            // PostgreSQL keeps this view the same for a whole transaction.
            DB::select('select pg_stat_clear_snapshot()');
            $blocked = DB::selectOne('select count(*) as count from pg_stat_activity where datname = current_database() and cardinality(pg_blocking_pids(pid)) > 0')->count;
            if ($blocked >= $count) {
                return;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);

        $this->fail("Only $blocked of $count processes wait for the lock, so the change takes no lock.");
    }

    private function platformAdmin(): User
    {
        $user = $this->user();
        $user->makeAdmin();

        return $user;
    }

    private function clubUser(OrganizationRole $role): User
    {
        $user = $this->user();
        app(OrganizationMembershipService::class)->addMember($this->club, $user, null, $role);

        return $user;
    }

    private function user(): User
    {
        $user = User::factory()->withoutOrganization()->create();
        $this->userIds[] = $user->id;

        return $user;
    }

    private function compartment(): Compartment
    {
        return Compartment::factory()->for(LockerBank::factory()->create(['organization_id' => $this->club->id]))->create();
    }

    /**
     * Only the rows of this test. The default organization stays.
     */
    private function deleteRows(): void
    {
        $organizationIds = Organization::query()->where('slug', 'sportverein-processes')->pluck('id');
        DB::table('compartment_accesses')->whereIn('organization_id', $organizationIds)->delete();
        DB::table('compartments')->whereIn('organization_id', $organizationIds)->delete();
        DB::table('locker_banks')->whereIn('organization_id', $organizationIds)->delete();
        DB::table('users')->whereIn('id', $this->userIds)->delete();
        DB::table('organizations')->whereIn('id', $organizationIds)->delete();
        DB::table('stored_events')->delete();
        DB::table('snapshots')->delete();
    }
}
