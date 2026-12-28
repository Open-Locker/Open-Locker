<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrganizationRole;
use App\Enums\Role;
use App\Exceptions\OrganizationMismatchException;
use App\Models\Compartment;
use App\Models\CompartmentAccess;
use App\Models\Group;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserGroupCompartmentAccess;
use App\Notifications\Auth\WebResetPasswordNotification;
use App\Notifications\Auth\WebVerifyEmailNotification;
use App\Services\CompartmentAccessService;
use App\Services\GroupAccessService;
use App\Services\OrganizationContext;
use App\Services\OrganizationMembershipService;
use App\Services\UserAdministrationService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use PhpMqtt\Client\Facades\MQTT;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fakes\FakeMqttClient;
use Tests\TestCase;
use Throwable;

/**
 * The executable specification of who may do what to which user account, and
 * who may open which compartment. The rules come from ADR-0067 (decisions 3,
 * 4, 9, 10, 13 and 20, notes of 2026-12-24 and 2026-12-25) and ADR-0022.
 *
 * Each table row is a target user, each column an action. Each cell calls the
 * service that does the action. An allowed action must have its effect. A
 * refused action must throw the right exception and change nothing.
 *
 * Codes:
 * - Y: allowed.
 * - N: refused.
 * - M: not a member. The service refuses the grant or the role because the
 *   user is not a member of the organization (decision 4).
 * - -: not applicable, for example a revoke when the user can hold no grant,
 *   or the removal of a person who is not a member, which changes nothing.
 *
 * The world of every case: organization A (the default) and B. All actors
 * and targets exist in every case. The setup admin stays a platform admin, so
 * the last-admin rule never decides a case (decision 13).
 *
 * One test runs all cases of one actor in one world, and undoes each case. A
 * failure lists each wrong case by its full name.
 */
class OrganizationAuthorizationMatrixTest extends TestCase
{
    use RefreshDatabase;

    private const ACTIONS = ['edit profile', 'change email', 'delete', 'send password reset', 'send verification email', 'grant access', 'revoke access', 'add to group', 'remove from group', 'change role', 'give admin role', 'take admin role', 'give manager role', 'take manager role', 'remove from organization'];

    /** Actions that use only the account, run in organization A too. */
    private const ACCOUNT_ACTIONS = ['edit profile', 'change email', 'delete', 'send password reset', 'send verification email', 'change role', 'give admin role', 'take admin role', 'give manager role', 'take manager role', 'remove from organization'];

    /**
     * Organization B. Grants use a compartment of B, groups are groups of B.
     */
    private const ORGANIZATION_B = [
        //                                          edit mail del  reset verif grant revok add  rem  role give take mgr+ mgr- leave
        'platform admin' => [
            'user only in A' => '                   Y    Y    Y    Y     Y     M     -     M    -    Y    M    M    M    M    -',
            'user only in B' => '                   Y    Y    Y    Y     Y     Y     Y     Y    Y    Y    Y    Y    Y    Y    Y',
            'user in A and B' => '                  Y    Y    Y    Y     Y     Y     Y     Y    Y    Y    Y    Y    Y    Y    Y',
            'manager in B' => '                     Y    Y    Y    Y     Y     Y     Y     Y    Y    Y    Y    Y    Y    Y    Y',
            'platform admin' => '                   Y    Y    Y    Y     Y     Y     Y     Y    Y    Y    Y    Y    Y    Y    Y',
            'another admin of A and B' => '         Y    Y    Y    Y     Y     Y     Y     Y    Y    Y    Y    Y    Y    Y    Y',
            'the actor' => '                        Y    Y    Y    Y     -     M     -     M    -    Y    M    M    M    M    -',
        ],
        'manager of B' => [
            'user only in A' => '                   N    N    N    N     N     M     -     M    -    N    N    N    N    N    -',
            'user only in B' => '                   Y    Y    N    Y     Y     Y     Y     Y    Y    N    N    N    N    N    Y',
            'user in A and B' => '                  N    N    N    N     N     Y     Y     Y    Y    N    N    N    N    N    Y',
            'manager in B' => '                     N    N    N    Y     Y     Y     Y     Y    Y    N    N    N    N    N    N',
            'platform admin' => '                   N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'another admin of A and B' => '         N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'the actor' => '                        Y    Y    N    Y     -     Y     Y     Y    Y    N    N    N    N    N    N',
        ],
        'manager of A' => [
            'user only in A' => '                   N    N    N    N     N     N     -     N    -    N    N    N    N    N    N',
            'user only in B' => '                   N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'user in A and B' => '                  N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'manager in B' => '                     N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'platform admin' => '                   N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'another admin of A and B' => '         N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'the actor' => '                        N    N    N    N     -     N     -     N    -    N    N    N    N    N    N',
        ],
        'organization admin of B' => [
            'user only in A' => '                   N    N    N    N     N     M     -     M    -    N    N    N    N    N    -',
            'user only in B' => '                   Y    Y    N    Y     Y     Y     Y     Y    Y    N    N    N    N    N    Y',
            'user in A and B' => '                  N    N    N    N     N     Y     Y     Y    Y    N    N    N    N    N    Y',
            'manager in B' => '                     Y    Y    N    Y     Y     Y     Y     Y    Y    N    N    N    N    N    Y',
            'platform admin' => '                   N    N    N    N     N     N     Y     N    Y    N    N    N    N    N    Y',
            'another admin of A and B' => '         N    N    N    N     N     N     Y     N    Y    N    N    N    N    N    N',
            // Decision 20: an admin does not act on the own account; the self-service profile covers it.
            'the actor' => '                        N    N    N    N     -     N     N     N    N    N    N    N    N    N    N',
        ],
        'organization admin of A and B' => [
            'user only in A' => '                   Y    Y    N    Y     Y     M     -     M    -    N    N    N    N    N    -',
            'user only in B' => '                   Y    Y    N    Y     Y     Y     Y     Y    Y    N    N    N    N    N    Y',
            'user in A and B' => '                  Y    Y    N    Y     Y     Y     Y     Y    Y    N    N    N    N    N    Y',
            'manager in B' => '                     Y    Y    N    Y     Y     Y     Y     Y    Y    N    N    N    N    N    Y',
            'platform admin' => '                   N    N    N    N     N     N     Y     N    Y    N    N    N    N    N    Y',
            'another admin of A and B' => '         N    N    N    N     N     N     Y     N    Y    N    N    N    N    N    N',
            // Decision 20: an admin does not act on the own account; the self-service profile covers it.
            'the actor' => '                        N    N    N    N     -     N     N     N    N    N    N    N    N    N    N',
        ],
        // The admin role of A gives no right in B. There, the actor has only the
        // rights of a manager, also for a revoke or a removal. But as the actor
        // is an admin, decision 20 covers the own account.
        'admin of A, manager of B' => [
            'user only in A' => '                   Y    Y    N    Y     Y     M     -     M    -    N    N    N    N    N    -',
            'user only in B' => '                   Y    Y    N    Y     Y     Y     Y     Y    Y    N    N    N    N    N    Y',
            'user in A and B' => '                  Y    Y    N    Y     Y     Y     Y     Y    Y    N    N    N    N    N    Y',
            'manager in B' => '                     N    N    N    Y     Y     Y     Y     Y    Y    N    N    N    N    N    N',
            'platform admin' => '                   N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'another admin of A and B' => '         N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'the actor' => '                        N    N    N    N     -     N     N     N    N    N    N    N    N    N    N',
        ],
        // The default organization has no special right in another one.
        'organization admin of A' => [
            'user only in A' => '                   N    N    N    N     N     N     -     N    -    N    N    N    N    N    N',
            'user only in B' => '                   N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'user in A and B' => '                  N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'manager in B' => '                     N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'platform admin' => '                   N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'another admin of A and B' => '         N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'the actor' => '                        N    N    N    N     -     N     -     N    -    N    N    N    N    N    N',
        ],
        'member of B' => [
            'user only in A' => '                   N    N    N    N     N     N     -     N    -    N    N    N    N    N    N',
            'user only in B' => '                   N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'user in A and B' => '                  N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'manager in B' => '                     N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'platform admin' => '                   N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'another admin of A and B' => '         N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'the actor' => '                        N    N    N    N     -     N     N     N    N    N    N    N    N    N    N',
        ],
    ];

    /**
     * Organization A, account actions only. An organization admin or manager of
     * B has no rights in it.
     */
    private const ORGANIZATION_A = [
        //                                          edit mail del  reset verif role give take mgr+ mgr- leave
        'manager of A' => [
            'user only in A' => '                   Y    Y    N    Y     Y     N    N    N    N    N    Y',
            'user only in B' => '                   N    N    N    N     N     N    N    N    N    N    -',
            'user in A and B' => '                  N    N    N    N     N     N    N    N    N    N    Y',
            'manager in B' => '                     N    N    N    N     N     N    N    N    N    N    -',
            'platform admin' => '                   N    N    N    N     N     N    N    N    N    N    N',
            'another admin of A and B' => '         N    N    N    N     N     N    N    N    N    N    N',
            'the actor' => '                        Y    Y    N    Y     -     N    N    N    N    N    N',
        ],
        'manager of B' => [
            'user only in A' => '                   N    N    N    N     N     N    N    N    N    N    N',
            'user only in B' => '                   N    N    N    N     N     N    N    N    N    N    N',
            'user in A and B' => '                  N    N    N    N     N     N    N    N    N    N    N',
            'manager in B' => '                     N    N    N    N     N     N    N    N    N    N    N',
            'platform admin' => '                   N    N    N    N     N     N    N    N    N    N    N',
            'another admin of A and B' => '         N    N    N    N     N     N    N    N    N    N    N',
            'the actor' => '                        N    N    N    N     -     N    N    N    N    N    N',
        ],
        'organization admin of B' => [
            'user only in A' => '                   N    N    N    N     N     N    N    N    N    N    N',
            'user only in B' => '                   N    N    N    N     N     N    N    N    N    N    N',
            'user in A and B' => '                  N    N    N    N     N     N    N    N    N    N    N',
            'manager in B' => '                     N    N    N    N     N     N    N    N    N    N    N',
            'platform admin' => '                   N    N    N    N     N     N    N    N    N    N    N',
            'another admin of A and B' => '         N    N    N    N     N     N    N    N    N    N    N',
            'the actor' => '                        N    N    N    N     -     N    N    N    N    N    N',
        ],
        'organization admin of A' => [
            'user only in A' => '                   Y    Y    N    Y     Y     N    N    N    N    N    Y',
            'user only in B' => '                   N    N    N    N     N     N    N    N    N    N    -',
            'user in A and B' => '                  N    N    N    N     N     N    N    N    N    N    Y',
            'manager in B' => '                     N    N    N    N     N     N    N    N    N    N    -',
            'platform admin' => '                   N    N    N    N     N     N    N    N    N    N    Y',
            'another admin of A and B' => '         N    N    N    N     N     N    N    N    N    N    N',
            'the actor' => '                        N    N    N    N     -     N    N    N    N    N    N',
        ],
        'organization admin of A and B' => [
            'user only in A' => '                   Y    Y    N    Y     Y     N    N    N    N    N    Y',
            'user only in B' => '                   Y    Y    N    Y     Y     N    N    N    N    N    -',
            'user in A and B' => '                  Y    Y    N    Y     Y     N    N    N    N    N    Y',
            'manager in B' => '                     Y    Y    N    Y     Y     N    N    N    N    N    -',
            'platform admin' => '                   N    N    N    N     N     N    N    N    N    N    Y',
            'another admin of A and B' => '         N    N    N    N     N     N    N    N    N    N    N',
            'the actor' => '                        N    N    N    N     -     N    N    N    N    N    N',
        ],
    ];

    /**
     * Who opens a compartment of A and of B: without a grant, with a direct
     * grant, and with a grant through a group. A grant counts only for a member
     * of the organization (ADR-0067 decisions 3 and 4). A platform admin opens
     * every compartment (note of 2026-12-24).
     */
    private const OPEN = [
        //                                   A: none direct group  B: none direct group
        'platform admin' => '                   Y    Y      Y         Y    Y      Y',
        'manager of A' => '                     Y    Y      Y         N    N      N',
        'manager of B' => '                     N    N      N         Y    Y      Y',
        'organization admin of A' => '          Y    Y      Y         N    N      N',
        'organization admin of B' => '          N    N      N         Y    Y      Y',
        'organization admin of A and B' => '    Y    Y      Y         Y    Y      Y',
        'admin of A, manager of B' => '         Y    Y      Y         Y    Y      Y',
        'member of B' => '                      N    N      N         N    Y      Y',
    ];

    private Organization $organizationA;

    private Organization $organizationB;

    /** @var array<string, User> */
    private array $actors = [];

    /** @var array<string, User> */
    private array $targets = [];

    private Compartment $grantCompartment;

    private Compartment $revokeCompartment;

    private Group $addGroup;

    private Group $removeGroup;

    private User $setupAdmin;

    private FakeMqttClient $mqtt;

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function actorsInOrganizations(): iterable
    {
        foreach (['B' => self::ORGANIZATION_B, 'A' => self::ORGANIZATION_A] as $organization => $table) {
            foreach (array_keys($table) as $actor) {
                yield "$actor, organization $organization" => [$organization, $actor];
            }
        }
    }

    #[DataProvider('actorsInOrganizations')]
    public function test_actions_on_users(string $organizationName, string $actor): void
    {
        [$rows, $actions] = $organizationName === 'B'
            ? [self::ORGANIZATION_B[$actor], self::ACTIONS]
            : [self::ORGANIZATION_A[$actor], self::ACCOUNT_ACTIONS];
        $organization = $organizationName === 'B' ? $this->organizationB : $this->organizationA;
        $expected = $cases = [];

        foreach ($rows as $target => $line) {
            foreach ($this->codes($line, count($actions)) as $index => $code) {
                if ($code === '-') {
                    continue;
                }

                $action = $actions[$index];
                $case = "$actor · $action · $target (organization $organizationName)";
                $expected[$case] = $code === 'M' ? 'not a member' : $this->allowedOrRefused($code);
                $cases[$case] = fn (): string => $this->act($organization, $actor, $target, $action);
            }
        }

        $this->assertResults($expected, $cases);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function openingActors(): iterable
    {
        foreach (array_keys(self::OPEN) as $actor) {
            yield $actor => [$actor];
        }
    }

    #[DataProvider('openingActors')]
    public function test_opening_a_compartment(string $actor): void
    {
        $compartments = ['A' => $this->compartmentIn($this->organizationA), 'B' => $this->compartmentIn($this->organizationB)];
        $codes = $this->codes(self::OPEN[$actor], 6);
        $expected = $cases = [];

        foreach ($compartments as $organizationName => $compartment) {
            foreach (['no grant', 'direct grant', 'group grant'] as $grant) {
                $case = "$actor · open · compartment of $organizationName · $grant";
                $expected[$case] = $this->allowedOrRefused(array_shift($codes));
                $cases[$case] = fn (): string => $this->open($this->fresh($this->actors[$actor]), $compartment, $grant);
            }
        }

        $this->assertResults($expected, $cases);
    }

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('organizations.multi_organization', true);
        Notification::fake();
        $this->mqtt = new FakeMqttClient;
        MQTT::shouldReceive('connection')->with('publisher')->andReturn($this->mqtt);

        $this->organizationA = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
        $this->organizationB = Organization::query()->create(['name' => 'Stadtwerke', 'slug' => 'stadtwerke']);

        $this->setupAdmin = User::factory()->create();
        $this->setupAdmin->makeAdmin();

        $this->actors['platform admin'] = User::factory()->create();
        $this->actors['platform admin']->makeAdmin();
        $this->actors['manager of A'] = $this->userIn([$this->organizationA], OrganizationRole::Manager);
        $this->actors['manager of B'] = $this->userIn([$this->organizationB], OrganizationRole::Manager);
        $this->actors['organization admin of B'] = $this->userIn([$this->organizationB], OrganizationRole::Admin);
        $this->actors['organization admin of A'] = $this->userIn([$this->organizationA], OrganizationRole::Admin);
        $this->actors['organization admin of A and B'] = $this->userIn([$this->organizationA, $this->organizationB], OrganizationRole::Admin);
        $this->actors['admin of A, manager of B'] = $this->userIn([$this->organizationA], OrganizationRole::Admin);
        app(OrganizationMembershipService::class)->addMember($this->organizationB, $this->actors['admin of A, manager of B'], null, OrganizationRole::Manager);
        $this->actors['member of B'] = $this->userIn([$this->organizationB]);

        $this->targets['user only in A'] = $this->userIn([$this->organizationA], verified: false);
        $this->targets['user only in B'] = $this->userIn([$this->organizationB], verified: false);
        $this->targets['user in A and B'] = $this->userIn([$this->organizationA, $this->organizationB], verified: false);
        $this->targets['manager in B'] = $this->userIn([$this->organizationB], OrganizationRole::Manager, verified: false);
        $this->targets['platform admin'] = $this->userIn([$this->organizationA, $this->organizationB], verified: false);
        $this->targets['platform admin']->makeAdmin();

        $this->targets['another admin of A and B'] = $this->userIn([$this->organizationA, $this->organizationB], OrganizationRole::Admin, verified: false);

        $this->grantCompartment = $this->compartmentIn($this->organizationB);
        $this->revokeCompartment = $this->compartmentIn($this->organizationB);
        $groups = app(GroupAccessService::class);
        $this->addGroup = Group::query()->findOrFail($groups->createGroup('Add', actor: $this->setupAdmin, organization: $this->organizationB)->id);
        $this->removeGroup = Group::query()->findOrFail($groups->createGroup('Remove', actor: $this->setupAdmin, organization: $this->organizationB)->id);
    }

    /**
     * @param  array<string, string>  $expected  The result of each case, by its name.
     * @param  array<string, Closure(): string>  $cases
     */
    private function assertResults(array $expected, array $cases): void
    {
        $this->assertGreaterThan(0, $this->rowsWritten(), 'PostgreSQL does not count the written rows.');
        $before = $this->databaseState();

        $actual = array_map($this->undone(...), $cases);

        // First, because a case that was not undone also makes later results wrong.
        $this->assertSame($before, $this->databaseState(), 'A case was not undone.');
        $this->assertSame($expected, $actual);
    }

    /**
     * Run one case and undo it, so that the next case sees no change of this
     * one. Each case loads its users again, because a user keeps its roles.
     *
     * This savepoint is plain SQL on purpose. Laravel does not count it, so a
     * service still commits as in production. The jobs and emails that wait for
     * the commit then run. DB::beginTransaction() would hold back the open
     * command.
     *
     * @param  Closure(): string  $case
     */
    private function undone(Closure $case): string
    {
        DB::unprepared('SAVEPOINT matrix_case');

        try {
            $result = $case();
        } catch (Throwable $exception) {
            $result = $exception::class.': '.$exception->getMessage();
        }

        DB::unprepared('ROLLBACK TO SAVEPOINT matrix_case; RELEASE SAVEPOINT matrix_case');
        app()->forgetScopedInstances();
        Notification::fake();
        $this->mqtt->published = [];

        return $result;
    }

    private function act(Organization $organization, string $actorName, string $targetName, string $action): string
    {
        $targetModel = $targetName === 'the actor' ? $this->actors[$actorName] : $this->targets[$targetName];
        $this->prepareTarget($organization, $this->fresh($targetModel), $action, isActor: $targetName === 'the actor');

        $actor = $this->fresh($this->actors[$actorName]);
        $target = $this->fresh($targetModel);
        $this->actingAs($actor);
        app(OrganizationContext::class)->set($organization);

        [$call, $hasEffect] = $this->callAndEffect($organization, $actor, $target, $action);
        $before = $this->rowsWritten();

        try {
            $call();
        } catch (AuthorizationException|OrganizationMismatchException $exception) {
            $result = $exception instanceof AuthorizationException ? 'refused' : 'not a member';

            return $this->rowsWritten() === $before && Notification::sentNotifications() === []
                ? $result
                : "$result, but something changed";
        }

        return $hasEffect() ? 'allowed' : 'allowed, but without the effect';
    }

    /**
     * The service call of an action, and the check of its effect.
     *
     * @return array{Closure(): mixed, Closure(): bool}
     */
    private function callAndEffect(Organization $organization, User $actor, User $target, string $action): array
    {
        $administration = app(UserAdministrationService::class);
        $access = app(CompartmentAccessService::class);
        $groups = app(GroupAccessService::class);

        $newEmail = "changed-{$target->id}@example.test";
        $newRole = $target->isPlatformAdmin() ? Role::User : Role::PlatformAdmin;
        $holds = fn (Compartment $compartment): bool => $access->hasActiveDirectAccess($this->fresh($target), $compartment);
        $isIn = fn (Group $group): bool => $group->activeMembers()->whereKey($target->id)->exists();
        $changeRole = fn (OrganizationRole $role): array => [
            fn () => $administration->changeOrganizationRole($actor, $target, $organization, $role),
            fn (): bool => $this->roleIn($organization, $target) === $role->value,
        ];

        return match ($action) {
            'edit profile' => [
                fn () => $administration->updateProfile($actor, $target, 'Changed', $target->last_name, $target->email),
                fn (): bool => $this->fresh($target)->first_name === 'Changed',
            ],
            'change email' => [
                fn () => $administration->updateProfile($actor, $target, $target->first_name, $target->last_name, $newEmail),
                fn (): bool => $this->fresh($target)->email === $newEmail && Notification::sent($target, WebVerifyEmailNotification::class)->count() === 1,
            ],
            'delete' => [
                fn () => $administration->deleteUser($actor, $target),
                fn (): bool => User::query()->whereKey($target->id)->doesntExist(),
            ],
            'send password reset' => [
                fn () => $administration->sendPasswordResetLink($actor, $target),
                fn (): bool => Notification::sent($target, WebResetPasswordNotification::class)->count() === 1,
            ],
            'send verification email' => [
                fn () => $administration->sendVerificationEmail($actor, $target),
                fn (): bool => Notification::sent($target, WebVerifyEmailNotification::class)->count() === 1,
            ],
            'grant access' => [
                fn () => $access->grantAccess($target, $this->grantCompartment, actor: $actor),
                fn (): bool => $holds($this->grantCompartment),
            ],
            'revoke access' => [
                fn () => $access->revokeAccess($target, $this->revokeCompartment, $actor),
                fn (): bool => ! $holds($this->revokeCompartment),
            ],
            'add to group' => [
                fn () => $groups->addUser($this->addGroup, $target, actor: $actor),
                fn (): bool => $isIn($this->addGroup),
            ],
            'remove from group' => [
                fn () => $groups->removeUser($this->removeGroup, $target, $actor),
                fn (): bool => ! $isIn($this->removeGroup),
            ],
            'change role' => [
                fn () => $administration->changeRole($actor, $target, $newRole),
                fn (): bool => $this->fresh($target)->isPlatformAdmin() === ($newRole === Role::PlatformAdmin),
            ],
            'give admin role' => $changeRole(OrganizationRole::Admin),
            'give manager role' => $changeRole(OrganizationRole::Manager),
            'take admin role', 'take manager role' => $changeRole(OrganizationRole::Member),
            'remove from organization' => [
                fn () => $administration->removeMembers($actor, $organization, [$target]),
                fn (): bool => $this->roleIn($organization, $target) === null && User::query()->whereKey($target->id)->exists(),
            ],
        };
    }

    /**
     * Give the target the grant, the group membership or the organization role
     * that the action takes or changes.
     */
    private function prepareTarget(Organization $organization, User $target, string $action, bool $isActor): void
    {
        // A new role must differ from the present one. Someone who is no member
        // stays without a role. The actor keeps the role that the case is about.
        $roleBefore = match ($action) {
            'give admin role', 'give manager role' => OrganizationRole::Member,
            'take admin role' => OrganizationRole::Admin,
            'take manager role' => OrganizationRole::Manager,
            default => null,
        };

        if ($roleBefore !== null && ! $isActor) {
            app(OrganizationMembershipService::class)->changeRole($organization, $target, $roleBefore);
        }

        if ($action === 'revoke access') {
            app(CompartmentAccessService::class)->grantAccess($target, $this->revokeCompartment, actor: $this->setupAdmin);
        }

        if ($action === 'remove from group') {
            app(GroupAccessService::class)->addUser($this->removeGroup, $target, actor: $this->setupAdmin);
        }
    }

    /**
     * Ask for the opening as the app does, and look at what the locker gets.
     */
    private function open(User $actor, Compartment $compartment, string $grant): string
    {
        $this->giveGrant($actor, $compartment, $grant);

        $decision = app(CompartmentAccessService::class)->requestOpen($this->fresh($actor), $compartment, requireAcceptedTerms: true);

        $commands = array_map(function (array $message): array {
            $payload = json_decode($message['payload'], true);

            return [$message['topic'], $payload['action'], $payload['transaction_id'], $payload['data']['compartment_number']];
        }, $this->mqtt->published);

        $openCommand = ["locker/{$compartment->locker_bank_id}/command", 'open_compartment', $decision['command_id'], $compartment->number];

        return match (true) {
            $decision['authorized'] && $commands === [$openCommand] => 'allowed',
            $decision['reason'] === 'missing_active_access' && $commands === [] => 'refused',
            default => json_encode(['decision' => $decision, 'commands' => $commands], JSON_THROW_ON_ERROR),
        };
    }

    /**
     * The services refuse a grant for a user who is not a member. Such a user
     * gets it as a member and then leaves, and the grant stays stored.
     */
    private function giveGrant(User $user, Compartment $compartment, string $grant): void
    {
        if ($grant === 'no grant') {
            return;
        }

        $organization = $compartment->organization;
        $memberships = app(OrganizationMembershipService::class);
        $isMember = $user->isMemberOfOrganization($organization->id);
        $memberships->addMember($organization, $user);

        if ($grant === 'direct grant') {
            app(CompartmentAccessService::class)->grantAccess($user, $compartment, actor: $this->setupAdmin);
        } else {
            $groups = app(GroupAccessService::class);
            $group = $groups->createGroup('Open', actor: $this->setupAdmin, organization: $organization);
            $groups->addUser($group, $user, actor: $this->setupAdmin);
            $groups->grantCompartmentAccess($group, $compartment, actor: $this->setupAdmin);
        }

        if (! $isMember) {
            $memberships->removeMember($organization, $user);
        }

        $stored = $grant === 'direct grant' ? CompartmentAccess::query() : UserGroupCompartmentAccess::query();
        $this->assertTrue($stored->active()->where('user_id', $user->id)->where('compartment_id', $compartment->id)->exists());
    }

    /**
     * How many rows this test has inserted, updated or deleted until now.
     */
    private function rowsWritten(): int
    {
        return (int) DB::scalar('select sum(n_tup_ins + n_tup_upd + n_tup_del) from pg_stat_xact_user_tables');
    }

    /**
     * A fingerprint of every row in the database.
     */
    private function databaseState(): string
    {
        $tables = array_map(
            static fn (string $table): string => "(select md5(coalesce(string_agg(t::text, '|' order by t::text), '')) from $table t)",
            Schema::getTableListing(schemaQualified: false),
        );

        return (string) DB::scalar('select concat_ws(\' \', '.implode(', ', $tables).')');
    }

    /**
     * @return list<string>
     */
    private function codes(string $line, int $count): array
    {
        $codes = preg_split('/\s+/', trim($line)) ?: [];
        $this->assertCount($count, $codes, "Wrong number of cells: $line");

        return $codes;
    }

    private function allowedOrRefused(?string $code): string
    {
        return match ($code) {
            'Y' => 'allowed',
            'N' => 'refused',
        };
    }

    private function roleIn(Organization $organization, User $user): ?string
    {
        return DB::table('organization_user')
            ->where('organization_id', $organization->id)
            ->where('user_id', $user->id)
            ->value('role');
    }

    private function fresh(User $user): User
    {
        return User::query()->findOrFail($user->id);
    }

    /**
     * @param  list<Organization>  $organizations
     */
    private function userIn(array $organizations, OrganizationRole $role = OrganizationRole::Member, bool $verified = true): User
    {
        $user = User::factory()->withoutOrganization()->create($verified ? [] : ['email_verified_at' => null]);

        foreach ($organizations as $organization) {
            app(OrganizationMembershipService::class)->addMember($organization, $user, null, $role);
        }

        return $user;
    }

    private function compartmentIn(Organization $organization): Compartment
    {
        return Compartment::factory()
            ->for(LockerBank::factory()->create(['organization_id' => $organization->id]))
            ->create();
    }
}
