<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\CompartmentDoorState;
use App\Events\CompartmentDoorStateUpdated;
use App\Models\Compartment;
use App\Models\User;
use App\Mqtt\Handlers\CompartmentSnapshotHandler;
use App\Reactors\CompartmentDoorStateBroadcastReactor;
use App\Services\CompartmentAccessService;
use App\Services\GroupAccessService;
use App\StorableEvents\CompartmentDoorStateChanged;
use Database\Factories\LockerBankFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class CompartmentDoorStateBroadcastTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    private function createRegularUser(): User
    {
        $user = User::factory()->create();
        $user->removeAdmin();

        return $user;
    }

    private function createAdminUser(): User
    {
        $admin = User::factory()->create();
        $admin->makeAdmin();

        return $admin;
    }

    private function grantGroupAccess(User $user, Compartment $compartment, User $admin): void
    {
        $groupService = app(GroupAccessService::class);
        $group = $groupService->createGroup('Team', actor: $admin);
        $groupService->addUser($group, $user, actor: $admin);
        $groupService->grantCompartmentAccess($group, $compartment, actor: $admin);
    }

    private function invokeDoorStateBroadcastReactor(
        Compartment $compartment,
        string $newDoorState,
        string $changedAtIso = '2026-06-24T10:00:00+00:00',
    ): void {
        $compartment->refresh();
        $previousDoorState = $compartment->door_state?->value ?? CompartmentDoorState::Unknown->value;

        app(CompartmentDoorStateBroadcastReactor::class)->onCompartmentDoorStateChanged(
            new CompartmentDoorStateChanged(
                lockerBankUuid: (string) $compartment->locker_bank_id,
                compartmentUuid: (string) $compartment->id,
                compartmentNumber: (int) $compartment->number,
                previousDoorState: $previousDoorState,
                newDoorState: $newDoorState,
                doorStateChangedAtIso8601: $changedAtIso,
                mqttMessageId: 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
            )
        );
    }

    public function test_door_state_change_broadcasts_to_eligible_access_holders_only(): void
    {
        Event::fake([CompartmentDoorStateUpdated::class]);

        $admin = $this->createAdminUser();
        $directUser = $this->createRegularUser();
        $groupUser = $this->createRegularUser();
        $bothUser = $this->createRegularUser();
        $revokedUser = $this->createRegularUser();
        $expiredUser = $this->createRegularUser();
        $outsider = $this->createRegularUser();

        $compartment = Compartment::factory()->create();
        $accessService = app(CompartmentAccessService::class);

        $accessService->grantAccess($directUser, $compartment, actor: $admin);
        $accessService->grantAccess($bothUser, $compartment, actor: $admin);
        $this->grantGroupAccess($groupUser, $compartment, $admin);
        $this->grantGroupAccess($bothUser, $compartment, $admin);

        $accessService->grantAccess($revokedUser, $compartment, actor: $admin);
        $accessService->revokeAccess($revokedUser, $compartment, actor: $admin);

        $accessService->grantAccess(
            $expiredUser,
            $compartment,
            expiresAt: now()->addMinute(),
            actor: $admin,
        );
        $this->travel(2)->minutes();

        $changedAt = '2026-06-24T12:30:00+00:00';

        $this->invokeDoorStateBroadcastReactor($compartment, 'open', $changedAt);

        Event::assertDispatched(CompartmentDoorStateUpdated::class, function (CompartmentDoorStateUpdated $event) use (
            $admin,
            $compartment,
            $directUser,
            $groupUser,
            $bothUser,
            $changedAt,
        ): bool {
            if ($event->compartmentUuid !== (string) $compartment->id) {
                return false;
            }

            if ($event->doorState !== 'open' || $event->doorStateChangedAtIso !== $changedAt) {
                return false;
            }

            $expectedRecipientIds = [
                $admin->id,
                $directUser->id,
                $groupUser->id,
                $bothUser->id,
            ];
            sort($expectedRecipientIds);

            $actualRecipientIds = $event->recipientUserIds;
            sort($actualRecipientIds);

            $this->assertSame($expectedRecipientIds, $actualRecipientIds);

            return true;
        });
    }

    public function test_snapshot_handler_projects_door_state_and_broadcasts_on_change(): void
    {
        Event::fake([CompartmentDoorStateUpdated::class]);

        $admin = $this->createAdminUser();
        $user = $this->createRegularUser();

        $lockerBank = LockerBankFactory::new()->create([
            'id' => '44444444-4444-4444-4444-444444444444',
        ]);

        $compartment = Compartment::factory()->for($lockerBank)->create([
            'number' => 1,
            'slave_id' => 1,
            'address' => 0,
            'door_state' => CompartmentDoorState::Unknown,
        ]);

        app(CompartmentAccessService::class)->grantAccess($user, $compartment, actor: $admin);

        $timestamp = '2026-04-14T19:33:05Z';
        $expectedChangedAt = Carbon::parse($timestamp)->toIso8601String();

        app(CompartmentSnapshotHandler::class)->handleMessage(
            "locker/{$lockerBank->id}/state/compartments",
            (string) json_encode([
                'message_id' => '33333333-3333-3333-3333-333333333333',
                'timestamp' => $timestamp,
                'compartments' => [
                    ['compartment_number' => 1, 'door_state' => 'closed'],
                ],
            ]),
        );

        $compartment->refresh();

        $this->assertSame(CompartmentDoorState::Closed, $compartment->door_state);

        Event::assertDispatched(CompartmentDoorStateUpdated::class, function (CompartmentDoorStateUpdated $event) use (
            $admin,
            $compartment,
            $user,
            $expectedChangedAt,
        ): bool {
            if ($event->compartmentUuid !== (string) $compartment->id) {
                return false;
            }

            if ($event->doorState !== 'closed' || $event->doorStateChangedAtIso !== $expectedChangedAt) {
                return false;
            }

            $expectedRecipientIds = [$admin->id, $user->id];
            sort($expectedRecipientIds);

            $actualRecipientIds = $event->recipientUserIds;
            sort($actualRecipientIds);

            $this->assertSame($expectedRecipientIds, $actualRecipientIds);

            return true;
        });
    }

    public function test_unchanged_snapshot_does_not_dispatch_door_state_broadcast(): void
    {
        Event::fake([CompartmentDoorStateUpdated::class]);

        $admin = $this->createAdminUser();
        $user = $this->createRegularUser();

        $lockerBank = LockerBankFactory::new()->create([
            'id' => '66666666-6666-6666-6666-666666666666',
        ]);

        $compartment = Compartment::factory()->for($lockerBank)->create([
            'number' => 1,
            'slave_id' => 1,
            'address' => 0,
            'door_state' => CompartmentDoorState::Closed,
        ]);

        app(CompartmentAccessService::class)->grantAccess($user, $compartment, actor: $admin);

        app(CompartmentSnapshotHandler::class)->handleMessage(
            "locker/{$lockerBank->id}/state/compartments",
            (string) json_encode([
                'message_id' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb',
                'timestamp' => '2026-04-14T12:00:00Z',
                'compartments' => [
                    ['compartment_number' => 1, 'door_state' => 'closed'],
                ],
            ]),
        );

        Event::assertNotDispatched(CompartmentDoorStateUpdated::class);
    }

    public function test_it_broadcasts_on_its_own_channel(): void
    {
        $user = $this->createRegularUser();
        $compartment = Compartment::factory()->create();
        $changedAt = '2026-06-24T15:00:00+00:00';

        $event = new CompartmentDoorStateUpdated(
            recipientUserIds: [$user->id],
            compartmentUuid: (string) $compartment->id,
            doorState: 'open',
            doorStateChangedAtIso: $changedAt,
        );

        $channels = array_map(static fn ($channel): string => (string) $channel, $event->broadcastOn());

        $this->assertSame(["private-users.{$user->id}.compartment-status"], $channels);
        $this->assertSame('compartment.door_state.updated', $event->broadcastAs());
        $this->assertSame([
            'compartment_id' => (string) $compartment->id,
            'door_state' => 'open',
            'door_state_changed_at' => $changedAt,
        ], $event->broadcastWith());
    }

    public function test_nothing_is_broadcast_for_unknown_compartment(): void
    {
        Event::fake([CompartmentDoorStateUpdated::class]);

        app(CompartmentDoorStateBroadcastReactor::class)->onCompartmentDoorStateChanged(
            new CompartmentDoorStateChanged(
                lockerBankUuid: '99999999-9999-9999-9999-999999999999',
                compartmentUuid: '00000000-0000-0000-0000-000000000000',
                compartmentNumber: 1,
                previousDoorState: 'unknown',
                newDoorState: 'closed',
                doorStateChangedAtIso8601: now()->toIso8601String(),
                mqttMessageId: 'cccccccc-cccc-cccc-cccc-cccccccccccc',
            ),
        );

        Event::assertNotDispatched(CompartmentDoorStateUpdated::class);
    }

    public function test_nothing_is_broadcast_when_nobody_can_see_the_compartment(): void
    {
        Event::fake([CompartmentDoorStateUpdated::class]);

        $compartment = Compartment::factory()->create();

        $this->invokeDoorStateBroadcastReactor($compartment, 'closed');

        Event::assertNotDispatched(CompartmentDoorStateUpdated::class);
    }
}
