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
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionUnionType;
use Spatie\EventSourcing\AggregateRoots\Exceptions\CouldNotPersistAggregate;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;
use Tests\Fakes\FakeMqttClient;
use Tests\TestCase;

class LockerBankAggregateReconstitutionTest extends TestCase
{
    use RefreshDatabase;

    public function test_locker_bank_aggregate_has_no_in_memory_state_or_event_handlers(): void
    {
        $reflection = new ReflectionClass(LockerBankAggregate::class);

        $ownProperties = array_filter(
            $reflection->getProperties(),
            static fn (ReflectionProperty $property): bool => $property->getDeclaringClass()->getName() === LockerBankAggregate::class,
        );
        $this->assertSame([], $ownProperties, 'LockerBankAggregate skips event replay and must remain stateless.');

        $handlerMethods = array_filter(
            $reflection->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED),
            static function (ReflectionMethod $method): bool {
                if ($method->getDeclaringClass()->getName() !== LockerBankAggregate::class) {
                    return false;
                }

                if (str_starts_with($method->getName(), 'apply')) {
                    return true;
                }

                $parameters = $method->getParameters();
                if ($parameters === []) {
                    return false;
                }

                $type = $parameters[0]->getType();
                if ($type === null) {
                    return true;
                }

                $namedTypes = $type instanceof ReflectionUnionType
                    ? $type->getTypes()
                    : ($type instanceof ReflectionNamedType ? [$type] : []);

                foreach ($namedTypes as $namedType) {
                    if ($namedType instanceof ReflectionNamedType && (
                        $namedType->getName() === 'mixed'
                        || is_a($namedType->getName(), ShouldBeStored::class, true)
                    )) {
                        return true;
                    }
                }

                return false;
            },
        );
        $this->assertSame(
            [],
            $handlerMethods,
            'LockerBankAggregate skips event replay and must not declare Spatie event handlers.',
        );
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
