<?php

declare(strict_types=1);

namespace App\StorableEvents;

use App\Support\Audit\NotAudited;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * Domain signal that a compartment's effective door state changed according to MQTT snapshot telemetry.
 */
#[NotAudited('High-volume door sensor telemetry.')]
class CompartmentDoorStateChanged extends ShouldBeStored
{
    public function __construct(
        public readonly string $lockerBankUuid,
        public readonly string $compartmentUuid,
        public readonly int $compartmentNumber,
        public readonly string $previousDoorState,
        public readonly string $newDoorState,
        public readonly string $doorStateChangedAtIso8601,
        public readonly string $mqttMessageId,
        // ADR-0067 decision 7. Null in events from before compartments had an
        // owner; the compartment row keeps the organization of its bank.
        public readonly ?int $organizationId = null,
    ) {}
}
