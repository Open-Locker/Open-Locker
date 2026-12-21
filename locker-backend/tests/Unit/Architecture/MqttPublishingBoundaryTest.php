<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use PHPUnit\Architecture\ArchitectureAsserts;
use PHPUnit\Framework\TestCase;

/**
 * Reactors send MQTT messages only through the typed publishers in
 * App\Mqtt\Publishers (ADR-0008). The MQTT client and the low-level
 * App\Mqtt\MqttPublisher skip the payload contract, so reactors do not use them.
 */
class MqttPublishingBoundaryTest extends TestCase
{
    use ArchitectureAsserts;

    public function test_reactors_do_not_use_the_low_level_publisher(): void
    {
        $reactors = $this->layer()->leaveByNameStart('App\\Reactors');
        $lowLevelPublisher = $this->layer()->leaveByNameStart('App\\Mqtt\\MqttPublisher');

        $this->assertDoesNotDependOn($reactors, $lowLevelPublisher);
    }

    public function test_reactors_do_not_use_the_mqtt_client(): void
    {
        // The vendor directory is not a layer, so check the imported names directly.
        $violations = [];
        foreach ($this->layer()->leaveByNameStart('App\\Reactors') as $reactor) {
            foreach ($reactor->uses as $use) {
                if (str_starts_with($use, 'PhpMqtt\\')) {
                    $violations[] = "$reactor->name <- $use";
                }
            }
        }

        $this->assertSame([], $violations, 'Publish through a typed publisher in App\\Mqtt\\Publishers.');
    }
}
