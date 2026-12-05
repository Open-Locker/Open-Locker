<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\LockerBankConnectionUpdated;
use App\Models\Compartment;
use App\Models\CompartmentAccess;
use App\Models\LockerBank;
use App\Models\User;
use App\StorableEvents\LockerConnectionLost;
use Carbon\CarbonImmutable;
use Database\Factories\LockerBankFactory;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event as EventFacade;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\TestCase;

class DetectOfflineLockersCommandTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: LockerBank, 1: User}
     */
    private function bankWithAccessHolder(array $attributes = []): array
    {
        $lockerBank = LockerBankFactory::new()->create($attributes);
        $compartment = Compartment::factory()->for($lockerBank)->create();
        $user = User::factory()->create();

        CompartmentAccess::factory()->create([
            'compartment_id' => $compartment->id,
            'user_id' => $user->id,
        ]);

        return [$lockerBank, $user];
    }

    public function test_stale_heartbeat_marks_bank_offline_records_event_and_broadcasts(): void
    {
        EventFacade::fake([LockerBankConnectionUpdated::class]);

        $this->travelTo(CarbonImmutable::parse('2026-12-04T12:00:00+00:00'));

        [$lockerBank, $user] = $this->bankWithAccessHolder([
            'connection_status' => 'online',
            'heartbeat_timeout_seconds' => 30,
            'last_heartbeat_at' => now()->subSeconds(31),
            'connection_status_changed_at' => null,
        ]);

        $this->artisan('locker:detect-offline')
            ->expectsOutputToContain('Detected 1 offline locker(s).')
            ->assertSuccessful();

        $lockerBank->refresh();

        $this->assertSame('offline', $lockerBank->connection_status);
        $this->assertNotNull($lockerBank->connection_status_changed_at);
        $this->assertSame(
            now()->getTimestamp(),
            $lockerBank->connection_status_changed_at?->getTimestamp()
        );

        $storedEvent = EloquentStoredEvent::query()
            ->where('event_class', LockerConnectionLost::class)
            ->sole();

        $properties = $storedEvent->event_properties;
        $this->assertSame((string) $lockerBank->id, $properties['lockerBankUuid'] ?? null);
        $this->assertSame(now()->toIso8601String(), $properties['detectedAtIso8601'] ?? null);
        $this->assertSame(
            $lockerBank->last_heartbeat_at?->toIso8601String(),
            $properties['lastHeartbeatAtIso8601'] ?? null
        );
        $this->assertSame('timeout', $properties['reason'] ?? null);

        EventFacade::assertDispatched(
            LockerBankConnectionUpdated::class,
            function (LockerBankConnectionUpdated $event) use ($lockerBank, $user): bool {
                return $event->lockerBankUuid === (string) $lockerBank->id
                    && $event->connectionStatus === 'offline'
                    && $event->connectionStatusChangedAtIso === now()->toIso8601String()
                    && in_array($user->id, $event->recipientUserIds, true);
            }
        );
    }

    public function test_heartbeat_exactly_at_timeout_keeps_bank_online(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T12:00:00+00:00'));

        $lockerBank = LockerBankFactory::new()->create([
            'connection_status' => 'online',
            'heartbeat_timeout_seconds' => 30,
            'last_heartbeat_at' => now()->subSeconds(30),
        ]);

        $this->artisan('locker:detect-offline')
            ->expectsOutputToContain('Detected 0 offline locker(s).')
            ->assertSuccessful();

        $this->assertSame('online', $lockerBank->refresh()->connection_status);
        $this->assertSame(0, EloquentStoredEvent::query()
            ->where('event_class', LockerConnectionLost::class)
            ->count());
    }

    public function test_recent_heartbeat_within_timeout_keeps_bank_online(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T12:00:00+00:00'));

        $lockerBank = LockerBankFactory::new()->create([
            'connection_status' => 'online',
            'heartbeat_timeout_seconds' => 30,
            'last_heartbeat_at' => now()->subSeconds(29),
        ]);

        $this->artisan('locker:detect-offline')->assertSuccessful();

        $this->assertSame('online', $lockerBank->refresh()->connection_status);
        $this->assertSame(0, EloquentStoredEvent::query()
            ->where('event_class', LockerConnectionLost::class)
            ->count());
    }

    public function test_already_offline_banks_are_ignored(): void
    {
        $lockerBank = LockerBankFactory::new()->create([
            'connection_status' => 'offline',
            'last_heartbeat_at' => now()->subMinutes(5),
            'connection_status_changed_at' => now()->subMinutes(2),
        ]);

        $this->artisan('locker:detect-offline')
            ->expectsOutputToContain('Detected 0 offline locker(s).')
            ->assertSuccessful();

        $this->assertSame('offline', $lockerBank->refresh()->connection_status);
        $this->assertSame(0, EloquentStoredEvent::query()
            ->where('event_class', LockerConnectionLost::class)
            ->count());
    }

    public function test_banks_without_a_heartbeat_are_ignored(): void
    {
        $lockerBank = LockerBankFactory::new()->create([
            'connection_status' => 'online',
            'last_heartbeat_at' => null,
        ]);

        $this->artisan('locker:detect-offline')->assertSuccessful();

        $this->assertSame('online', $lockerBank->refresh()->connection_status);
        $this->assertSame(0, EloquentStoredEvent::query()
            ->where('event_class', LockerConnectionLost::class)
            ->count());
    }

    public function test_non_positive_timeout_seconds_fall_back_to_one_second(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T12:00:00+00:00'));

        $stillOnline = LockerBankFactory::new()->create([
            'connection_status' => 'online',
            'heartbeat_timeout_seconds' => 0,
            'last_heartbeat_at' => now()->subSeconds(1),
        ]);

        $timedOut = LockerBankFactory::new()->create([
            'connection_status' => 'online',
            'heartbeat_timeout_seconds' => 0,
            'last_heartbeat_at' => now()->subSeconds(2),
        ]);

        $this->artisan('locker:detect-offline')
            ->expectsOutputToContain('Detected 1 offline locker(s).')
            ->assertSuccessful();

        $this->assertSame('online', $stillOnline->refresh()->connection_status);
        $this->assertSame('offline', $timedOut->refresh()->connection_status);
        $this->assertSame(1, EloquentStoredEvent::query()
            ->where('event_class', LockerConnectionLost::class)
            ->count());
    }

    public function test_dry_run_reports_count_without_persisting_changes_or_events(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T12:00:00+00:00'));

        $lockerBank = LockerBankFactory::new()->create([
            'connection_status' => 'online',
            'heartbeat_timeout_seconds' => 30,
            'last_heartbeat_at' => now()->subSeconds(45),
            'connection_status_changed_at' => null,
        ]);

        $this->artisan('locker:detect-offline', ['--dry-run' => true])
            ->expectsOutputToContain('Detected 1 offline locker(s). (dry-run)')
            ->assertSuccessful();

        $this->assertSame('online', $lockerBank->refresh()->connection_status);
        $this->assertNull($lockerBank->connection_status_changed_at);
        $this->assertSame(0, EloquentStoredEvent::query()
            ->where('event_class', LockerConnectionLost::class)
            ->count());
    }

    public function test_running_twice_only_records_one_connection_lost_event(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T12:00:00+00:00'));

        LockerBankFactory::new()->create([
            'connection_status' => 'online',
            'heartbeat_timeout_seconds' => 30,
            'last_heartbeat_at' => now()->subSeconds(60),
        ]);

        $this->artisan('locker:detect-offline')
            ->expectsOutputToContain('Detected 1 offline locker(s).')
            ->assertSuccessful();

        $this->artisan('locker:detect-offline')
            ->expectsOutputToContain('Detected 0 offline locker(s).')
            ->assertSuccessful();

        $this->assertSame(1, EloquentStoredEvent::query()
            ->where('event_class', LockerConnectionLost::class)
            ->count());
    }

    public function test_detect_offline_command_is_scheduled_every_minute_without_overlap(): void
    {
        $this->app->make(Kernel::class)->bootstrap();

        $events = collect(app(Schedule::class)->events())
            ->filter(static function (Event $event): bool {
                $command = $event->command ?? '';

                return str_contains($command, 'locker:detect-offline');
            });

        $this->assertCount(1, $events);

        $scheduled = $events->first();
        $this->assertNotNull($scheduled);
        $this->assertSame('* * * * *', $scheduled->expression);
        $this->assertStringContainsString('locker:detect-offline', $scheduled->command ?? '');
        $this->assertTrue($scheduled->withoutOverlapping);
    }
}
