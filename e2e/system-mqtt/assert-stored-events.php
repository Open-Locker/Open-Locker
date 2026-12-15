<?php

declare(strict_types=1);

use App\Models\Compartment;
use App\Models\CompartmentOpenRequest;
use App\Models\LockerBank;
use App\Models\MqttUser;
use App\StorableEvents\CommandResponseReceived;
use App\StorableEvents\CompartmentDoorOpenDetected;
use App\StorableEvents\CompartmentDoorStateChanged;
use App\StorableEvents\CompartmentOpenAcknowledged;
use App\StorableEvents\CompartmentOpenAuthorized;
use App\StorableEvents\CompartmentOpeningRequested;
use App\StorableEvents\CompartmentOpenRequested;
use App\StorableEvents\DeviceEventReceived;
use App\StorableEvents\LockerConnectionRestored;
use App\StorableEvents\LockerProvisioningTokenIssued;
use App\StorableEvents\LockerWasProvisioned;
use Illuminate\Support\Facades\DB;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;

require __DIR__.'/bootstrap.php';

$fixturePath = $argv[1] ?? '';
$fixture = is_string($fixturePath) && $fixturePath !== ''
    ? json_decode((string) file_get_contents($fixturePath), true)
    : null;

if (! is_array($fixture) || ! is_string($fixture['locker_bank_id'] ?? null) || ! is_string($fixture['compartment_id'] ?? null)) {
    fwrite(STDERR, "usage: assert-stored-events.php <fixture.json>\n");
    exit(1);
}

$lockerBankId = $fixture['locker_bank_id'];
$compartmentId = $fixture['compartment_id'];
$organizationId = is_int($fixture['organization_id'] ?? null) ? $fixture['organization_id'] : null;

$required = [
    LockerWasProvisioned::class,
    LockerConnectionRestored::class,
    CompartmentDoorStateChanged::class,
    CompartmentOpenRequested::class,
    CompartmentOpenAuthorized::class,
    CompartmentOpeningRequested::class,
    CommandResponseReceived::class,
    CompartmentOpenAcknowledged::class,
    DeviceEventReceived::class,
    CompartmentDoorOpenDetected::class,
];

$missing = [];
foreach ($required as $eventClass) {
    $count = EloquentStoredEvent::query()->where('event_class', $eventClass)->count();
    fwrite(STDOUT, sprintf("event %-60s %d\n", $eventClass, $count));
    if ($count < 1) {
        $missing[] = $eventClass;
    }
}

$doorStates = EloquentStoredEvent::query()
    ->where('event_class', CompartmentDoorStateChanged::class)
    ->orderBy('id')
    ->get()
    ->map(function (EloquentStoredEvent $event): string {
        $properties = $event->event_properties;

        return is_array($properties) && is_string($properties['newDoorState'] ?? null)
            ? $properties['newDoorState']
            : '?';
    })
    ->all();

fwrite(STDOUT, 'door_states '.json_encode($doorStates)."\n");

$response = EloquentStoredEvent::query()
    ->where('event_class', CommandResponseReceived::class)
    ->orderBy('id')
    ->first();
$responseProperties = $response?->event_properties;
$responseAction = is_array($responseProperties) ? ($responseProperties['action'] ?? null) : null;
$responseResult = is_array($responseProperties) ? ($responseProperties['result'] ?? null) : null;
fwrite(STDOUT, "command_response {$responseAction} {$responseResult}\n");

$openRequest = CompartmentOpenRequest::query()->where('compartment_id', $compartmentId)->first();
fwrite(STDOUT, 'open_request '.($openRequest?->status->value ?? 'missing').' '.($openRequest?->authorization_type ?? '')."\n");

$lockerBank = LockerBank::query()->find($lockerBankId);
$compartment = Compartment::query()->find($compartmentId);
$mqttUser = MqttUser::query()->where('locker_bank_id', $lockerBankId)->where('enabled', true)->first();
$failedJobs = DB::table('failed_jobs')->count();

fwrite(STDOUT, 'read_model connection='.($lockerBank->connection_status ?? 'missing')
    .' door='.($compartment?->door_state->value ?? 'missing')
    .' mqtt_user='.($mqttUser !== null ? 'enabled' : 'missing')
    .' failed_jobs='.$failedJobs."\n");

$failures = $missing;
if ($doorStates !== ['closed', 'open', 'closed']) {
    $failures[] = 'door state sequence';
}
if ($responseAction !== 'open_compartment' || $responseResult !== 'success') {
    $failures[] = 'command response';
}
if ($openRequest === null || $openRequest->status->value !== 'opened' || $openRequest->authorization_type !== 'granted_access') {
    $failures[] = 'open request read model';
}
if ($lockerBank === null || $lockerBank->connection_status !== 'online' || $compartment === null || $compartment->door_state->value !== 'closed') {
    $failures[] = 'final read model';
}
if ($mqttUser === null) {
    $failures[] = 'mqtt identity';
}
$tokenEvent = EloquentStoredEvent::query()
    ->where('event_class', LockerProvisioningTokenIssued::class)
    ->where('event_properties->lockerBankUuid', $lockerBankId)
    ->latest('id')
    ->first();
$tokenOrganizationId = is_array($tokenEvent?->event_properties) ? ($tokenEvent->event_properties['organizationId'] ?? null) : null;
fwrite(STDOUT, 'organization bank='.($lockerBank->organization_id ?? 'missing').' token_event='.($tokenOrganizationId ?? 'missing').' expected='.($organizationId ?? 'missing')."\n");
if ($organizationId === null || $lockerBank === null || $lockerBank->organization_id !== $organizationId || $tokenOrganizationId !== $organizationId) {
    $failures[] = 'organization of the locker bank';
}
if ($failedJobs !== 0) {
    $failures[] = "failed jobs ({$failedJobs})";
}

if ($failures !== []) {
    fwrite(STDERR, 'stored-event assertions failed: '.implode(', ', $failures)."\n");
    exit(1);
}

fwrite(STDOUT, "stored events and read model match the slice\n");
