<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Aggregates\LockerBankAggregate;
use Database\Factories\CompartmentFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpMqtt\Client\Facades\MQTT;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Spatie\EventSourcing\AggregateRoots\Exceptions\CouldNotPersistAggregate;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\Fakes\FakeMqttClient;
use Tests\TestCase;

class LockerBankAggregateReconstitutionTest extends TestCase
{
    use RefreshDatabase;

    public function test_locker_bank_aggregate_has_no_in_memory_state_or_apply_handlers(): void
    {
        $reflection = new ReflectionClass(LockerBankAggregate::class);

        $ownProperties = array_filter(
            $reflection->getProperties(),
            static fn (ReflectionProperty $property): bool => $property->getDeclaringClass()->getName() === LockerBankAggregate::class,
        );
        $this->assertSame([], $ownProperties, 'LockerBankAggregate skips event replay and must remain stateless.');

        $applyMethods = array_filter(
            $reflection->getMethods(),
            static fn (ReflectionMethod $method): bool => $method->getDeclaringClass()->getName() === LockerBankAggregate::class
                && str_starts_with($method->getName(), 'apply'),
        );
        $this->assertSame([], $applyMethods, 'LockerBankAggregate skips event replay and must not declare apply* handlers.');
    }

    public function test_sequential_opens_assign_consecutive_versions_without_replaying_event_history(): void
    {
        $compartment = CompartmentFactory::new()->create(['number' => 1]);
        $lockerBankUuid = (string) $compartment->locker_bank_id;

        MQTT::shouldReceive('connection')
            ->with('publisher')
            ->andReturn(new FakeMqttClient);

        for ($i = 0; $i < 3; $i++) {
            LockerBankAggregate::retrieve($lockerBankUuid)
                ->requestCompartmentOpening($compartment)
                ->persist();
        }

        $versions = EloquentStoredEvent::query()
            ->where('aggregate_uuid', $lockerBankUuid)
            ->orderBy('aggregate_version')
            ->pluck('aggregate_version')
            ->all();

        $this->assertSame([1, 2, 3], $versions);

        DB::flushQueryLog();
        DB::enableQueryLog();

        LockerBankAggregate::retrieve($lockerBankUuid);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $queries);
        $this->assertStringContainsString('max', strtolower($queries[0]['query']));
    }

    public function test_optimistic_concurrency_still_rejects_stale_aggregate_version(): void
    {
        $compartment = CompartmentFactory::new()->create(['number' => 1]);
        $lockerBankUuid = (string) $compartment->locker_bank_id;

        MQTT::shouldReceive('connection')
            ->with('publisher')
            ->andReturn(new FakeMqttClient);

        $first = LockerBankAggregate::retrieve($lockerBankUuid);
        $second = LockerBankAggregate::retrieve($lockerBankUuid);

        $first->requestCompartmentOpening($compartment)->persist();

        $this->expectException(CouldNotPersistAggregate::class);

        $second->requestCompartmentOpening($compartment)->persist();
    }
}
