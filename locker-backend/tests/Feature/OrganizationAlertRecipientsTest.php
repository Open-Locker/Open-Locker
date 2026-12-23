<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Aggregates\UserRoleAggregate;
use App\Enums\OrganizationRole;
use App\Enums\Role;
use App\Events\CompartmentDoorStateUpdated;
use App\Events\CompartmentNoteUpdated;
use App\Events\LockerBankConnectionUpdated;
use App\Models\Compartment;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\CompartmentHelpRequestedNotification;
use App\Notifications\Security\CompartmentOpenDeviationNotification;
use App\Reactors\CompartmentHelpRequestAlertReactor;
use App\Reactors\CompartmentOpenDeviationAlertReactor;
use App\Services\CompartmentAccessService;
use App\Services\OrganizationContext;
use App\Services\OrganizationMembershipService;
use App\Services\UserAdministrationService;
use App\StorableEvents\CompartmentContentNoteUpdated;
use App\StorableEvents\CompartmentDoorAlreadyOpen;
use App\StorableEvents\CompartmentDoorStateChanged;
use App\StorableEvents\CompartmentHelpRequested;
use App\StorableEvents\CompartmentOpenNotDetected;
use App\StorableEvents\CompartmentUncommandedOpenDetected;
use App\StorableEvents\LockerConnectionLost;
use Filament\Notifications\BroadcastNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Who hears about a compartment of organization B (#493). Organization A is
 * the default organization.
 */
class OrganizationAlertRecipientsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organizationB;

    private Compartment $compartmentOfB;

    private Compartment $compartmentOfA;

    /** Installation admin, member of A only. */
    private User $installationAdminOfA;

    /** Installation manager, member of A only. */
    private User $managerOfA;

    /** Installation manager, member of A and B. */
    private User $managerOfBoth;

    /** Organization admin of B, no installation role. */
    private User $adminOfB;

    /** Organization admin of A, no installation role. */
    private User $organizationAdminOfA;

    private User $memberOfB;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('organizations.multi_organization', true);

        $organizationA = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
        $this->organizationB = Organization::query()->create(['name' => 'Stadtwerke', 'slug' => 'stadtwerke']);

        $this->installationAdminOfA = User::factory()->create();
        $this->installationAdminOfA->makeAdmin();
        $this->managerOfA = $this->manager();
        $this->managerOfBoth = $this->manager();
        $this->join($this->organizationB, $this->managerOfBoth);

        $this->organizationAdminOfA = User::factory()->withoutOrganization()->create();
        $this->join($organizationA, $this->organizationAdminOfA, OrganizationRole::Admin);
        $this->adminOfB = User::factory()->withoutOrganization()->create();
        $this->join($this->organizationB, $this->adminOfB, OrganizationRole::Admin);
        $this->memberOfB = User::factory()->withoutOrganization()->create();
        $this->join($this->organizationB, $this->memberOfB);

        $this->compartmentOfA = Compartment::factory()->create();
        $this->compartmentOfB = Compartment::factory()
            ->for(LockerBank::factory()->create(['organization_id' => $this->organizationB->id]))
            ->create();
    }

    /**
     * @return iterable<string, array{0: string, 1: class-string}>
     */
    public static function alerts(): iterable
    {
        yield 'help request' => ['help', CompartmentHelpRequestedNotification::class];
        yield 'jammed door' => ['jammed', CompartmentOpenDeviationNotification::class];
        yield 'already open' => ['already_open', CompartmentOpenDeviationNotification::class];
        yield 'uncommanded open' => ['uncommanded', CompartmentOpenDeviationNotification::class];
    }

    /**
     * @param  class-string  $email
     */
    #[DataProvider('alerts')]
    public function test_an_alert_of_b_reaches_only_the_operators_of_b(string $alert, string $email): void
    {
        Notification::fake();

        $this->raise($alert, $this->compartmentOfB);

        foreach ([$email, BroadcastNotification::class] as $notification) {
            Notification::assertSentTo([$this->adminOfB, $this->managerOfBoth], $notification);
            Notification::assertNotSentTo(
                [$this->installationAdminOfA, $this->managerOfA, $this->organizationAdminOfA, $this->memberOfB],
                $notification,
            );
        }
    }

    /**
     * @param  class-string  $email
     */
    #[DataProvider('alerts')]
    public function test_an_alert_of_a_reaches_the_operators_of_a_and_not_the_admin_of_b(string $alert, string $email): void
    {
        Notification::fake();

        $this->raise($alert, $this->compartmentOfA);

        foreach ([$email, BroadcastNotification::class] as $notification) {
            Notification::assertSentTo(
                [$this->installationAdminOfA, $this->managerOfA, $this->managerOfBoth, $this->organizationAdminOfA],
                $notification,
            );
            Notification::assertNotSentTo([$this->adminOfB, $this->memberOfB], $notification);
        }
    }

    /**
     * @param  class-string  $email
     */
    #[DataProvider('alerts')]
    public function test_an_alert_is_sent_once_to_a_user_with_both_kinds_of_role(string $alert, string $email): void
    {
        $this->grantManagerRole($this->adminOfB);
        Notification::fake();

        $this->raise($alert, $this->compartmentOfB);

        Notification::assertSentToTimes($this->adminOfB, $email, 1);
    }

    /**
     * @param  class-string  $email
     */
    #[DataProvider('alerts')]
    public function test_an_alert_without_an_operator_in_the_organization_is_only_logged(string $alert, string $email): void
    {
        $organizationC = Organization::query()->create(['name' => 'Empty', 'slug' => 'empty']);
        $compartment = Compartment::factory()
            ->for(LockerBank::factory()->create(['organization_id' => $organizationC->id]))
            ->create();
        Notification::fake();
        Log::spy();

        $this->raise($alert, $compartment);

        Notification::assertNothingSent();
        Log::shouldHaveReceived('warning')->once();
    }

    /**
     * The owner is unknown after the deletion, so sending to all operators
     * could give personal data to another organization.
     *
     * @param  class-string  $email
     */
    #[DataProvider('alerts')]
    public function test_an_alert_of_a_deleted_locker_bank_is_only_logged(string $alert, string $email): void
    {
        $compartment = $this->compartmentOfB;
        LockerBank::query()->whereKey($compartment->locker_bank_id)->sole()->delete();
        $this->assertModelMissing($compartment);
        Notification::fake();
        Log::spy();

        $this->raise($alert, $compartment);

        Notification::assertNothingSent();
        Log::shouldHaveReceived('warning')->once();
    }

    /**
     * Every account comes from UserAdministrationService::createMember() or
     * the membership backfill, so each role holder is a member of the default
     * organization and stays a recipient.
     *
     * @param  class-string  $email
     */
    #[DataProvider('alerts')]
    public function test_a_single_organization_installation_keeps_its_recipients(string $alert, string $email): void
    {
        config()->set('organizations.multi_organization', false);
        $created = app(UserAdministrationService::class)->createMember([
            'email' => 'new-manager@example.com',
            'first_name' => 'New',
            'last_name' => 'Manager',
            'password' => 'secret-password',
        ], $this->installationAdminOfA->id);
        app(UserAdministrationService::class)->changeRole($this->installationAdminOfA, $created, Role::Manager);
        $plainUser = User::factory()->create();
        Notification::fake();

        $this->raise($alert, $this->compartmentOfA);

        foreach ([$email, BroadcastNotification::class] as $notification) {
            Notification::assertSentTo([$this->installationAdminOfA, $this->managerOfA, $created], $notification);
            Notification::assertNotSentTo($plainUser, $notification);
        }
    }

    /**
     * The panel request acts in A. The worker has no organization, so the
     * reactor must take B from the compartment.
     */
    public function test_a_queued_alert_without_a_context_finds_the_organization(): void
    {
        config()->set('queue.default', 'database');
        Notification::fake();
        app(OrganizationContext::class)->set($this->compartmentOfA->organization);

        event($this->helpRequest($this->compartmentOfB));
        event($this->jammedDoor($this->compartmentOfB));

        $this->assertSame(2, DB::table('jobs')->where('queue', 'events')->count());
        Notification::assertNothingSent();

        app()->forgetScopedInstances();
        $this->assertNull(app(OrganizationContext::class)->explicit());
        // --once has no memory limit; the daemon stops at 128 MB, which the
        // process of a full suite run exceeds.
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'events', '--once' => true])->assertSuccessful();
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'events', '--once' => true])->assertSuccessful();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        foreach ([CompartmentHelpRequestedNotification::class, CompartmentOpenDeviationNotification::class] as $notification) {
            Notification::assertSentTo([$this->adminOfB, $this->managerOfBoth], $notification);
            Notification::assertNotSentTo([$this->installationAdminOfA, $this->managerOfA], $notification);
        }
    }

    public function test_door_state_and_connection_broadcasts_add_the_organization_admin_and_keep_the_installation_roles(): void
    {
        $this->grantAccessToMemberOfB();
        Event::fake([CompartmentDoorStateUpdated::class, LockerBankConnectionUpdated::class]);
        $expected = $this->ids($this->adminOfB, $this->memberOfB, $this->managerOfBoth, $this->managerOfA, $this->installationAdminOfA);

        event(new CompartmentDoorStateChanged(
            lockerBankUuid: (string) $this->compartmentOfB->locker_bank_id,
            compartmentUuid: (string) $this->compartmentOfB->id,
            compartmentNumber: $this->compartmentOfB->number,
            previousDoorState: 'closed',
            newDoorState: 'open',
            doorStateChangedAtIso8601: now()->toIso8601String(),
            mqttMessageId: 'msg-1',
        ));
        event(new LockerConnectionLost(
            lockerBankUuid: (string) $this->compartmentOfB->locker_bank_id,
            detectedAtIso8601: now()->toIso8601String(),
        ));

        Event::assertDispatched(
            CompartmentDoorStateUpdated::class,
            fn (CompartmentDoorStateUpdated $event): bool => $this->sorted($event->recipientUserIds) === $expected,
        );
        Event::assertDispatched(
            LockerBankConnectionUpdated::class,
            fn (LockerBankConnectionUpdated $event): bool => $this->sorted($event->recipientUserIds) === $expected,
        );
    }

    /**
     * The note is free text of a member, so an installation role gets it only
     * as a member of the organization.
     */
    public function test_a_note_broadcast_stays_in_the_organization(): void
    {
        $this->grantAccessToMemberOfB();
        Event::fake([CompartmentNoteUpdated::class]);

        event(new CompartmentContentNoteUpdated(
            compartmentUuid: (string) $this->compartmentOfB->id,
            actorUserId: $this->memberOfB->id,
            note: 'Key of Ms. Example',
            updatedAtIso8601: now()->toIso8601String(),
        ));

        Event::assertDispatched(
            CompartmentNoteUpdated::class,
            fn (CompartmentNoteUpdated $event): bool => $this->sorted($event->recipientUserIds)
                === $this->ids($this->adminOfB, $this->memberOfB, $this->managerOfBoth),
        );
    }

    private function raise(string $alert, Compartment $compartment): void
    {
        match ($alert) {
            'help' => app(CompartmentHelpRequestAlertReactor::class)->onCompartmentHelpRequested($this->helpRequest($compartment)),
            'jammed' => app(CompartmentOpenDeviationAlertReactor::class)->onCompartmentOpenNotDetected($this->jammedDoor($compartment)),
            'already_open' => app(CompartmentOpenDeviationAlertReactor::class)->onCompartmentDoorAlreadyOpen(new CompartmentDoorAlreadyOpen(...$this->doorArguments($compartment))),
            'uncommanded' => app(CompartmentOpenDeviationAlertReactor::class)->onCompartmentUncommandedOpenDetected(new CompartmentUncommandedOpenDetected(
                lockerBankUuid: (string) $compartment->locker_bank_id,
                compartmentUuid: (string) $compartment->id,
                compartmentNumber: $compartment->number,
            )),
        };
    }

    private function helpRequest(Compartment $compartment): CompartmentHelpRequested
    {
        return new CompartmentHelpRequested(
            helpRequestUuid: 'help-1',
            compartmentUuid: (string) $compartment->id,
            actorUserId: $this->memberOfB->id,
            message: 'Door is stuck.',
            requestedAtIso8601: now()->toIso8601String(),
            callbackPhone: '+49 30 1234567',
        );
    }

    private function jammedDoor(Compartment $compartment): CompartmentOpenNotDetected
    {
        return new CompartmentOpenNotDetected(...$this->doorArguments($compartment));
    }

    /**
     * @return array{lockerBankUuid: string, compartmentUuid: string, compartmentNumber: int, transactionId: string}
     */
    private function doorArguments(Compartment $compartment): array
    {
        return [
            'lockerBankUuid' => (string) $compartment->locker_bank_id,
            'compartmentUuid' => (string) $compartment->id,
            'compartmentNumber' => $compartment->number,
            'transactionId' => 'txn-1',
        ];
    }

    private function grantAccessToMemberOfB(): void
    {
        app(CompartmentAccessService::class)->grantAccess($this->memberOfB, $this->compartmentOfB, actor: $this->adminOfB);
    }

    private function manager(): User
    {
        $manager = User::factory()->create();
        $this->grantManagerRole($manager);

        return $manager;
    }

    private function grantManagerRole(User $user): void
    {
        UserRoleAggregate::retrieve(UserRoleAggregate::aggregateUuidFor($user->id))
            ->grantRole($user->id, Role::Manager->value, null, now())
            ->persist();
        $user->flushPermissionCache();
    }

    private function join(Organization $organization, User $user, OrganizationRole $role = OrganizationRole::Member): void
    {
        app(OrganizationMembershipService::class)->addMember($organization, $user, role: $role);
    }

    /**
     * @return list<int>
     */
    private function ids(User ...$users): array
    {
        return $this->sorted(array_map(static fn (User $user): int => $user->id, array_values($users)));
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }
}
