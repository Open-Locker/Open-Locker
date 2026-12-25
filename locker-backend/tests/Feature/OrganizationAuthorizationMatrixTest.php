<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrganizationRole;
use App\Enums\Role;
use App\Exceptions\OrganizationMismatchException;
use App\Filament\Resources\GroupResource;
use App\Filament\Resources\GroupResource\Pages\EditGroup;
use App\Filament\Resources\GroupResource\RelationManagers\MembersRelationManager;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Filament\Resources\UserResource\RelationManagers\CompartmentAccessesRelationManager;
use App\Models\Compartment;
use App\Models\CompartmentAccess;
use App\Models\Group;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\Auth\WebResetPasswordNotification;
use App\Notifications\Auth\WebVerifyEmailNotification;
use App\Services\CompartmentAccessService;
use App\Services\GroupAccessService;
use App\Services\OrganizationContext;
use App\Services\OrganizationMembershipService;
use App\Services\UserAdministrationService;
use Closure;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;
use Throwable;

/**
 * The executable specification of who may do what to which user account
 * (ADR-0067 decisions 9, 10, 13, 17 and 20, and ADR-0022 for platform admin
 * accounts).
 *
 * Each table row is a target user, each column an action. Each cell runs
 * twice: against the services, which hold the real authorization, and
 * against the admin panel (HTTP and Livewire), which must not offer more.
 *
 * Codes:
 * - Y: allowed. The service allows it, and the panel offers it and it works.
 * - N: refused. The service refuses it, and the panel does not offer it; a
 *   crafted call changes nothing.
 * - S: service only. A right in the installation or in the organization of the
 *   user allows it, but the panel of this tenant does not show the user
 *   (decision 17).
 * - M: not a member. The service refuses the grant or the role because the
 *   user is not a member of the organization (decision 4); the panel does not
 *   offer it.
 * - -: not applicable, for example a revoke when the user can hold no grant,
 *   or the removal of a person who is not a member, which changes nothing.
 *
 * The world of every case: organization A (the default) and B. All actors
 * and targets exist in every case. The setup admin stays a platform admin, so
 * the last-admin rule never decides a case (decision 13).
 */
class OrganizationAuthorizationMatrixTest extends TestCase
{
    use RefreshDatabase;

    private const ACTIONS = ['view', 'edit profile', 'change email', 'delete', 'send password reset', 'send verification email', 'grant access', 'revoke access', 'add to group', 'remove from group', 'change role', 'give admin role', 'take admin role', 'give manager role', 'take manager role', 'remove from organization'];

    /** Actions that use only the account, run in tenant A too. */
    private const ACCOUNT_ACTIONS = ['view', 'edit profile', 'change email', 'delete', 'send password reset', 'send verification email', 'change role', 'give admin role', 'take admin role', 'give manager role', 'take manager role', 'remove from organization'];

    /**
     * Tenant B. Grants use a compartment of B, groups are groups of B.
     */
    private const TENANT_B = [
        //                                          view edit mail del  reset verif grant revok add  rem  role give take mgr+ mgr- leave
        'platform admin' => [
            'user only in A' => '                   N    S    S    S    S     S     M     -     M    -    S    M    M    M    M    -',
            'user only in B' => '                   Y    Y    Y    Y    Y     Y     Y     Y     Y    Y    Y    Y    Y    Y    Y    Y',
            'user in A and B' => '                  Y    Y    Y    Y    Y     Y     Y     Y     Y    Y    Y    Y    Y    Y    Y    Y',
            'manager in B' => '                     Y    Y    Y    Y    Y     Y     Y     Y     Y    Y    Y    Y    Y    Y    Y    Y',
            'platform admin' => '                   Y    Y    Y    Y    Y     Y     Y     Y     Y    Y    Y    Y    Y    Y    Y    Y',
            'another admin of A and B' => '         Y    Y    Y    Y    Y     Y     Y     Y     Y    Y    Y    Y    Y    Y    Y    Y',
            'the actor' => '                        N    S    S    S    S     -     M     -     M    -    S    M    M    M    M    -',
        ],
        'manager of B' => [
            'user only in A' => '                   N    N    N    N    N     N     M     -     M    -    N    N    N    N    N    -',
            'user only in B' => '                   Y    Y    Y    N    Y     Y     Y     Y     Y    Y    N    N    N    N    N    Y',
            'user in A and B' => '                  Y    N    N    N    N     N     Y     Y     Y    Y    N    N    N    N    N    Y',
            'manager in B' => '                     Y    Y    Y    N    Y     Y     Y     Y     Y    Y    N    N    N    N    N    N',
            'platform admin' => '                   Y    N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'another admin of A and B' => '         Y    N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'the actor' => '                        Y    Y    Y    N    Y     -     Y     Y     Y    Y    N    N    N    N    N    N',
        ],
        'manager of A' => [
            'user only in A' => '                   N    N    N    N    N     N     N     -     N    -    N    N    N    N    N    N',
            'user only in B' => '                   N    N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'user in A and B' => '                  N    N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'manager in B' => '                     N    N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'platform admin' => '                   N    N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'another admin of A and B' => '         N    N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'the actor' => '                        N    N    N    N    N     -     N     -     N    -    N    N    N    N    N    N',
        ],
        'organization admin of B' => [
            'user only in A' => '                   N    N    N    N    N     N     M     -     M    -    N    N    N    N    N    -',
            'user only in B' => '                   Y    Y    Y    N    Y     Y     Y     Y     Y    Y    N    N    N    N    N    Y',
            'user in A and B' => '                  Y    N    N    N    N     N     Y     Y     Y    Y    N    N    N    N    N    Y',
            'manager in B' => '                     Y    Y    Y    N    Y     Y     Y     Y     Y    Y    N    N    N    N    N    Y',
            'platform admin' => '                   Y    N    N    N    N     N     N     Y     N    Y    N    N    N    N    N    Y',
            'another admin of A and B' => '         Y    N    N    N    N     N     N     Y     N    Y    N    N    N    N    N    N',
            // Decision 20: no panel action on the own account; the self-service profile covers it.
            'the actor' => '                        Y    N    N    N    N     -     N     N     N    N    N    N    N    N    N    N',
        ],
        'organization admin of A and B' => [
            'user only in A' => '                   N    S    S    N    S     S     M     -     M    -    N    N    N    N    N    -',
            'user only in B' => '                   Y    Y    Y    N    Y     Y     Y     Y     Y    Y    N    N    N    N    N    Y',
            'user in A and B' => '                  Y    Y    Y    N    Y     Y     Y     Y     Y    Y    N    N    N    N    N    Y',
            'manager in B' => '                     Y    Y    Y    N    Y     Y     Y     Y     Y    Y    N    N    N    N    N    Y',
            'platform admin' => '                   Y    N    N    N    N     N     N     Y     N    Y    N    N    N    N    N    Y',
            'another admin of A and B' => '         Y    N    N    N    N     N     N     Y     N    Y    N    N    N    N    N    N',
            // Decision 20: no panel action on the own account; the self-service profile covers it.
            'the actor' => '                        Y    N    N    N    N     -     N     N     N    N    N    N    N    N    N    N',
        ],
        // The admin role of A gives no right in B. There, the actor has only the
        // rights of a manager, also for a revoke or a removal. But as the actor
        // is an admin, decision 20 covers the own account.
        'admin of A, manager of B' => [
            'user only in A' => '                   N    S    S    N    S     S     M     -     M    -    N    N    N    N    N    -',
            'user only in B' => '                   Y    Y    Y    N    Y     Y     Y     Y     Y    Y    N    N    N    N    N    Y',
            'user in A and B' => '                  Y    Y    Y    N    Y     Y     Y     Y     Y    Y    N    N    N    N    N    Y',
            'manager in B' => '                     Y    Y    Y    N    Y     Y     Y     Y     Y    Y    N    N    N    N    N    N',
            'platform admin' => '                   Y    N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'another admin of A and B' => '         Y    N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'the actor' => '                        Y    N    N    N    N     -     N     N     N    N    N    N    N    N    N    N',
        ],
        // The default organization has no special right in another one.
        'organization admin of A' => [
            'user only in A' => '                   N    N    N    N    N     N     N     -     N    -    N    N    N    N    N    N',
            'user only in B' => '                   N    N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'user in A and B' => '                  N    N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'manager in B' => '                     N    N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'platform admin' => '                   N    N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'another admin of A and B' => '         N    N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'the actor' => '                        N    N    N    N    N     -     N     -     N    -    N    N    N    N    N    N',
        ],
        'member of B' => [
            'user only in A' => '                   N    N    N    N    N     N     N     -     N    -    N    N    N    N    N    N',
            'user only in B' => '                   N    N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'user in A and B' => '                  N    N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'manager in B' => '                     N    N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'platform admin' => '                   N    N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'another admin of A and B' => '         N    N    N    N    N     N     N     N     N    N    N    N    N    N    N    N',
            'the actor' => '                        N    N    N    N    N     -     N     N     N    N    N    N    N    N    N    N',
        ],
    ];

    /**
     * Tenant A, account actions only. An organization admin or manager of B has
     * no access to tenant A and no rights in it.
     */
    private const TENANT_A = [
        //                                          view edit mail del  reset verif role give take mgr+ mgr- leave
        'manager of A' => [
            'user only in A' => '                   Y    Y    Y    N    Y     Y     N    N    N    N    N    Y',
            'user only in B' => '                   N    N    N    N    N     N     N    N    N    N    N    -',
            'user in A and B' => '                  Y    N    N    N    N     N     N    N    N    N    N    Y',
            'manager in B' => '                     N    N    N    N    N     N     N    N    N    N    N    -',
            'platform admin' => '                   Y    N    N    N    N     N     N    N    N    N    N    N',
            'another admin of A and B' => '         Y    N    N    N    N     N     N    N    N    N    N    N',
            'the actor' => '                        Y    Y    Y    N    Y     -     N    N    N    N    N    N',
        ],
        'manager of B' => [
            'user only in A' => '                   N    N    N    N    N     N     N    N    N    N    N    N',
            'user only in B' => '                   N    N    N    N    N     N     N    N    N    N    N    N',
            'user in A and B' => '                  N    N    N    N    N     N     N    N    N    N    N    N',
            'manager in B' => '                     N    N    N    N    N     N     N    N    N    N    N    N',
            'platform admin' => '                   N    N    N    N    N     N     N    N    N    N    N    N',
            'another admin of A and B' => '         N    N    N    N    N     N     N    N    N    N    N    N',
            'the actor' => '                        N    N    N    N    N     -     N    N    N    N    N    N',
        ],
        'organization admin of B' => [
            'user only in A' => '                   N    N    N    N    N     N     N    N    N    N    N    N',
            'user only in B' => '                   N    N    N    N    N     N     N    N    N    N    N    N',
            'user in A and B' => '                  N    N    N    N    N     N     N    N    N    N    N    N',
            'manager in B' => '                     N    N    N    N    N     N     N    N    N    N    N    N',
            'platform admin' => '                   N    N    N    N    N     N     N    N    N    N    N    N',
            'another admin of A and B' => '         N    N    N    N    N     N     N    N    N    N    N    N',
            'the actor' => '                        N    N    N    N    N     -     N    N    N    N    N    N',
        ],
        'organization admin of A' => [
            'user only in A' => '                   Y    Y    Y    N    Y     Y     N    N    N    N    N    Y',
            'user only in B' => '                   N    N    N    N    N     N     N    N    N    N    N    -',
            'user in A and B' => '                  Y    N    N    N    N     N     N    N    N    N    N    Y',
            'manager in B' => '                     N    N    N    N    N     N     N    N    N    N    N    -',
            'platform admin' => '                   Y    N    N    N    N     N     N    N    N    N    N    Y',
            'another admin of A and B' => '         Y    N    N    N    N     N     N    N    N    N    N    N',
            'the actor' => '                        Y    N    N    N    N     -     N    N    N    N    N    N',
        ],
        'organization admin of A and B' => [
            'user only in A' => '                   Y    Y    Y    N    Y     Y     N    N    N    N    N    Y',
            'user only in B' => '                   N    S    S    N    S     S     N    N    N    N    N    -',
            'user in A and B' => '                  Y    Y    Y    N    Y     Y     N    N    N    N    N    Y',
            'manager in B' => '                     N    S    S    N    S     S     N    N    N    N    N    -',
            'platform admin' => '                   Y    N    N    N    N     N     N    N    N    N    N    Y',
            'another admin of A and B' => '         Y    N    N    N    N     N     N    N    N    N    N    N',
            'the actor' => '                        Y    N    N    N    N     -     N    N    N    N    N    N',
        ],
    ];

    /**
     * Cells where the current code and the ADRs disagree, or where the ADRs
     * disagree with each other. The table keeps the ADR-0067 expectation; the
     * test reports the observed result and skips the cell until the maintainer
     * decides.
     *
     * @var array<string, string>
     */
    private const OPEN = [];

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

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: string, 4: string}>
     */
    public static function cells(): iterable
    {
        foreach (['B' => [self::TENANT_B, self::ACTIONS], 'A' => [self::TENANT_A, self::ACCOUNT_ACTIONS]] as $tenant => [$table, $actions]) {
            foreach ($table as $actor => $rows) {
                foreach ($rows as $target => $line) {
                    $codes = preg_split('/\s+/', trim($line)) ?: [];
                    self::assertCount(count($actions), $codes, "Tenant $tenant, $actor, $target: wrong number of cells.");

                    foreach ($actions as $index => $action) {
                        $code = $codes[$index];

                        if ($code === '-') {
                            continue;
                        }

                        yield sprintf('%s · %s · %s → %s (tenant %s)', $actor, $target, $action, self::describe($code), $tenant) => [$tenant, $actor, $target, $action, $code];
                    }
                }
            }
        }
    }

    #[DataProvider('cells')]
    public function test_cell(string $tenant, string $actor, string $target, string $action, string $code): void
    {
        $actual = $this->observe($tenant, $actor, $target, $action);
        $this->assertCell($tenant, $actor, $target, $action, $code, $actual);
    }

    /**
     * @param  array{service: ?string, panel: string}  $actual
     */
    protected function assertCell(string $tenant, string $actor, string $target, string $action, string $code, array $actual): void
    {
        $key = "$tenant|$actor|$target|$action";
        $expected = self::expectedFor($action, $code);

        if (array_key_exists($key, self::OPEN)) {
            $this->markTestSkipped(sprintf('Open question (%s): ADR expects %s, observed %s.', self::OPEN[$key], json_encode($expected), json_encode($actual)));
        }

        $this->assertSame($expected, $actual);
    }

    /**
     * @return array{service: ?string, panel: string}
     */
    protected static function expectedFor(string $action, string $code): array
    {
        return [
            'service' => $action === 'view' ? null : match ($code) {
                'Y', 'S' => 'allowed',
                'M' => 'not a member',
                default => 'refused',
            },
            'panel' => $code === 'Y' ? 'allowed' : 'refused',
        ];
    }

    protected static function describe(string $code): string
    {
        return match ($code) {
            'Y' => 'allowed',
            'S' => 'service only',
            'M' => 'not a member',
            default => 'refused',
        };
    }

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('organizations.multi_organization', true);
        Filament::setCurrentPanel('admin');
        Notification::fake();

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

        $this->grantCompartment = $this->compartmentInB();
        $this->revokeCompartment = $this->compartmentInB();
        $groups = app(GroupAccessService::class);
        $this->addGroup = Group::query()->findOrFail($groups->createGroup('Add', actor: $this->setupAdmin, organization: $this->organizationB)->id);
        $this->removeGroup = Group::query()->findOrFail($groups->createGroup('Remove', actor: $this->setupAdmin, organization: $this->organizationB)->id);
    }

    /**
     * @return array{service: ?string, panel: string}
     */
    protected function observe(string $tenant, string $actorName, string $targetName, string $action): array
    {
        $organization = $tenant === 'A' ? $this->organizationA : $this->organizationB;
        $targetId = ($targetName === 'the actor' ? $this->actors[$actorName] : $this->targets[$targetName])->id;
        $actorId = $this->actors[$actorName]->id;
        $this->prepareTarget($organization, $targetId, $action);

        DB::beginTransaction();
        $panel = $this->panelResult($organization, $this->fresh($actorId), $this->fresh($targetId), $action);
        DB::rollBack();

        $service = null;
        if ($action !== 'view') {
            Notification::fake();
            $this->actingAs($this->fresh($actorId));
            app(OrganizationContext::class)->set($organization);
            $service = $this->serviceResult($organization, $this->fresh($actorId), $this->fresh($targetId), $action);
        }

        return ['service' => $service, 'panel' => $panel];
    }

    /**
     * Give the target the grant, the group membership or the organization role
     * that the action takes or changes.
     */
    private function prepareTarget(Organization $organization, int $targetId, string $action): void
    {
        $target = $this->fresh($targetId);

        // The role changes in the panel need the other role first. Someone who
        // is no member stays without a role.
        $roleBefore = match ($action) {
            'give admin role', 'give manager role' => OrganizationRole::Member,
            'take admin role' => OrganizationRole::Admin,
            'take manager role' => OrganizationRole::Manager,
            default => null,
        };

        if ($roleBefore !== null) {
            app(OrganizationMembershipService::class)->changeRole($organization, $target, $roleBefore);
        }

        if ($action === 'revoke access') {
            app(CompartmentAccessService::class)->grantAccess($target, $this->revokeCompartment, actor: $this->setupAdmin);
        }

        if ($action === 'remove from group') {
            app(GroupAccessService::class)->addUser($this->removeGroup, $target, actor: $this->setupAdmin);
        }
    }

    private function serviceResult(Organization $organization, User $actor, User $target, string $action): string
    {
        $administration = app(UserAdministrationService::class);
        $access = app(CompartmentAccessService::class);
        $groups = app(GroupAccessService::class);

        try {
            $allowed = match ($action) {
                'edit profile', 'change email' => $administration->canManageAccount($actor, $target),
                'delete' => $administration->deleteUser($actor, $target),
                'send password reset' => $administration->sendPasswordResetLink($actor, $target) !== '',
                'send verification email' => $administration->sendVerificationEmail($actor, $target),
                'grant access' => $this->succeeds(fn () => $access->grantAccess($target, $this->grantCompartment, actor: $actor)),
                'revoke access' => $this->succeeds(fn () => $access->revokeAccess($target, $this->revokeCompartment, $actor)),
                'add to group' => $this->succeeds(fn () => $groups->addUser($this->addGroup, $target, actor: $actor)),
                'remove from group' => $this->succeeds(fn () => $groups->removeUser($this->removeGroup, $target, $actor)),
                'change role' => $administration->changeRole($actor, $target, Role::PlatformAdmin),
                'give admin role' => $this->succeeds(fn () => $administration->changeOrganizationRole($actor, $target, $organization, OrganizationRole::Admin)),
                'give manager role' => $this->succeeds(fn () => $administration->changeOrganizationRole($actor, $target, $organization, OrganizationRole::Manager)),
                'take admin role', 'take manager role' => $this->succeeds(fn () => $administration->changeOrganizationRole($actor, $target, $organization, OrganizationRole::Member)),
                'remove from organization' => $this->succeeds(fn () => $administration->removeMembers($actor, $organization, [$target])),
            };
        } catch (AuthorizationException) {
            return 'refused';
        } catch (OrganizationMismatchException) {
            return 'not a member';
        }

        return $allowed ? 'allowed' : 'refused';
    }

    private function panelResult(Organization $tenant, User $actor, User $target, string $action): string
    {
        // The real entry: panel access, tenant access and the record lookup.
        if ($this->actingAs($actor)->get(UserResource::getUrl('index', tenant: $tenant))->status() !== 200) {
            return 'refused';
        }

        $page = $this->actingAs($actor)->get(UserResource::getUrl('edit', ['record' => $target], tenant: $tenant))->status();
        Filament::setTenant($tenant);
        $this->actingAs($actor);

        if (in_array($action, ['add to group', 'remove from group'], true)) {
            return $this->groupPanelResult($target, $action === 'add to group');
        }

        if ($page !== 200) {
            return 'refused';
        }

        return match ($action) {
            'view' => $this->listShows($target) ? 'allowed' : 'refused',
            'edit profile' => $this->saves($target, ['first_name' => 'Changed'], fn (User $user): bool => $user->first_name === 'Changed') ? 'allowed' : 'refused',
            'change email' => $this->saves($target, ['email' => 'changed-'.$target->id.'@example.test'], fn (User $user): bool => $user->email === 'changed-'.$target->id.'@example.test') ? 'allowed' : 'refused',
            'delete' => $this->editPageAction($target, 'delete', [], fn (): bool => User::query()->whereKey($target->id)->doesntExist()),
            'send password reset' => $this->editPageAction($target, 'sendPasswordResetLink', [], fn (): bool => $this->wasNotified($target, WebResetPasswordNotification::class)),
            'send verification email' => $this->editPageAction($target, 'sendVerificationEmail', [], fn (): bool => $this->wasNotified($target, WebVerifyEmailNotification::class)),
            'change role' => $this->changesRole($target),
            'give admin role' => $this->editPageAction($target, 'makeOrganizationAdmin', [], fn (): bool => $this->fresh($target->id)->isAdminOfOrganization($tenant->id)),
            'take admin role' => $this->editPageAction($target, 'removeOrganizationAdmin', [], fn (): bool => ! $this->fresh($target->id)->isAdminOfOrganization($tenant->id)),
            'give manager role' => $this->editPageAction($target, 'makeManager', [], fn (): bool => $this->fresh($target->id)->isManagerOfOrganization($tenant->id)),
            'take manager role' => $this->editPageAction($target, 'removeManager', [], fn (): bool => ! $this->fresh($target->id)->isManagerOfOrganization($tenant->id)),
            'remove from organization' => $this->editPageAction($target, 'removeFromOrganization', [], fn (): bool => ! $this->fresh($target->id)->isMemberOfOrganization($tenant->id)),
            'grant access' => $this->grantsOnUserPage($target),
            'revoke access' => $this->revokesOnUserPage($target),
        };
    }

    /**
     * The new role differs from the current one, so a refused call cannot
     * look like an effect.
     */
    private function changesRole(User $target): string
    {
        $before = $target->roleNames();
        $role = in_array(Role::PlatformAdmin->value, $before, true) ? Role::User : Role::PlatformAdmin;

        return $this->editPageAction($target, 'changeRole', ['role' => $role->value], fn (): bool => $this->fresh($target->id)->roleNames() !== $before);
    }

    /**
     * Visibility and effect are separate results. "allowed" needs both,
     * "refused" needs neither. Any other mix is a defect of the panel.
     */
    private function outcome(bool $offered, bool $effect): string
    {
        return match (true) {
            $offered && $effect => 'allowed',
            ! $offered && ! $effect => 'refused',
            $offered => 'offered without effect',
            default => 'changed while not offered',
        };
    }

    private function listShows(User $target): bool
    {
        $records = Livewire::test(ListUsers::class)->instance()->getTableRecords();

        return collect($records->items())->contains(fn (User $user): bool => $user->is($target));
    }

    /**
     * @param  array<string, string>  $data
     * @param  Closure(User): bool  $changed
     */
    private function saves(User $target, array $data, Closure $changed): bool
    {
        $this->attempt(fn () => Livewire::test(EditUser::class, ['record' => $target->getKey()])->fillForm($data)->call('save'));

        return $changed($this->fresh($target->id));
    }

    /**
     * A hidden action is still called, as a crafted request would.
     *
     * @param  array<string, string>  $data
     * @param  Closure(): bool  $effect
     */
    private function editPageAction(User $target, string $name, array $data, Closure $effect): string
    {
        $visible = $this->attempt(fn () => Livewire::test(EditUser::class, ['record' => $target->getKey()])->assertActionVisible($name));
        $this->attempt(fn () => Livewire::test(EditUser::class, ['record' => $target->getKey()])->callAction($name, $data));

        return $this->outcome($visible, $effect());
    }

    private function grantsOnUserPage(User $target): string
    {
        $component = Livewire::test(CompartmentAccessesRelationManager::class, ['ownerRecord' => $target, 'pageClass' => EditUser::class]);
        $visible = $this->attempt(fn () => $component->assertActionVisible(TestAction::make('grantAccess')->table()));
        $offered = array_key_exists((string) $this->grantCompartment->id, (new ReflectionMethod(CompartmentAccessesRelationManager::class, 'grantableCompartmentOptions'))->invoke($component->instance()));
        $this->attempt(fn () => $component->callAction(TestAction::make('grantAccess')->table(), data: ['compartment_ids' => [(string) $this->grantCompartment->id]]));

        return $this->outcome($visible && $offered, app(CompartmentAccessService::class)->hasActiveDirectAccess($target, $this->grantCompartment));
    }

    private function revokesOnUserPage(User $target): string
    {
        $grant = CompartmentAccess::query()->where('user_id', $target->id)->where('compartment_id', $this->revokeCompartment->id)->sole();
        $component = Livewire::test(CompartmentAccessesRelationManager::class, ['ownerRecord' => $target, 'pageClass' => EditUser::class]);
        $visible = $this->attempt(fn () => $component->assertActionVisible(TestAction::make('revokeAccess')->table($grant)));
        $this->attempt(fn () => $component->callAction(TestAction::make('revokeAccess')->table($grant)));

        return $this->outcome($visible, ! app(CompartmentAccessService::class)->hasActiveDirectAccess($target, $this->revokeCompartment));
    }

    private function groupPanelResult(User $target, bool $add): string
    {
        $group = $add ? $this->addGroup : $this->removeGroup;

        if ($this->get(GroupResource::getUrl('edit', ['record' => $group], tenant: $this->organizationB))->status() !== 200) {
            return 'refused';
        }

        Filament::setTenant($this->organizationB);
        $component = Livewire::test(MembersRelationManager::class, ['ownerRecord' => $group, 'pageClass' => EditGroup::class]);
        $isMember = fn (): bool => $group->activeMembers()->whereKey($target->id)->exists();

        if ($add) {
            $visible = $this->attempt(fn () => $component->assertActionVisible(TestAction::make('addMember')->table()));
            $offered = array_key_exists((string) $target->id, (new ReflectionMethod(MembersRelationManager::class, 'addableUserOptions'))->invoke($component->instance()));
            $this->attempt(fn () => $component->callAction(TestAction::make('addMember')->table(), data: ['user_ids' => [(string) $target->id]]));

            return $this->outcome($visible && $offered, $isMember());
        }

        $visible = $this->attempt(fn () => $component->assertActionVisible(TestAction::make('removeMember')->table($target)));
        $this->attempt(fn () => $component->callAction(TestAction::make('removeMember')->table($target)));

        return $this->outcome($visible, ! $isMember());
    }

    /**
     * @param  class-string  $notification
     */
    private function wasNotified(User $target, string $notification): bool
    {
        return Notification::sent($target, $notification)->isNotEmpty();
    }

    private function attempt(Closure $call): bool
    {
        try {
            $call();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function succeeds(Closure $call): bool
    {
        $call();

        return true;
    }

    private function fresh(int $id): User
    {
        return User::query()->findOrFail($id);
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

    private function compartmentInB(): Compartment
    {
        return Compartment::factory()
            ->for(LockerBank::factory()->create(['organization_id' => $this->organizationB->id]))
            ->create();
    }
}
