<?php

declare(strict_types=1);

use App\Enums\LockerAdapterType;
use App\Enums\LockerFeedbackType;
use App\Models\Compartment;
use App\Models\CompartmentAccess;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Services\LockerProvisioningService;
use App\Services\OrganizationMembershipService;
use Illuminate\Support\Facades\Artisan;

require __DIR__.'/bootstrap.php';

$fixturePath = $argv[1] ?? '';
if ($fixturePath === '') {
    fwrite(STDERR, "usage: seed.php <fixture.json>\n");
    exit(1);
}

$email = 'e2e-user@example.com';
$password = getenv('E2E_USER_PASSWORD');
$apiBase = getenv('E2E_API_BASE');
$brokerUrl = getenv('E2E_BROKER_URL');

if (! is_string($password) || $password === '' || ! is_string($apiBase) || $apiBase === '' || ! is_string($brokerUrl) || $brokerUrl === '') {
    fwrite(STDERR, "E2E_USER_PASSWORD, E2E_API_BASE and E2E_BROKER_URL must be set.\n");
    exit(1);
}

$admin = User::factory()->create([
    'email' => 'e2e-admin@example.com',
    'password' => 'unused-admin-password',
]);
$admin->makeAdmin();

// Walking skeleton (ADR-0067): the bank, its token and the user belong to a
// second organization, created the way an operator does it.
config()->set('organizations.multi_organization', true);
$organizationAdmin = User::factory()->create([
    'email' => 'e2e-org-admin@example.com',
    'password' => 'unused-org-admin-password',
]);
if (Artisan::call('organizations:create', ['name' => 'E2E Organization', '--slug' => 'e2e-org', '--admin' => $organizationAdmin->email]) !== 0) {
    fwrite(STDERR, 'organizations:create failed: '.Artisan::output());
    exit(1);
}
$organization = Organization::query()->where('slug', 'e2e-org')->firstOrFail();

$lockerBank = LockerBank::factory()->create([
    'organization_id' => $organization->id,
    'name' => 'E2E Bank',
    'adapter_type' => LockerAdapterType::Rs485LockBoard,
    'feedback_type' => LockerFeedbackType::DoorOpening,
]);

$compartment = Compartment::factory()->create([
    'locker_bank_id' => $lockerBank->id,
    'number' => 1,
    'slave_id' => 1,
    'address' => 0,
]);

$user = User::factory()->create([
    'email' => $email,
    'password' => $password,
    'email_verified_at' => now(),
]);
app(OrganizationMembershipService::class)->addMember($organization, $user);

CompartmentAccess::factory()->create([
    'user_id' => $user->id,
    'compartment_id' => $compartment->id,
    'granted_by_user_id' => $admin->id,
    'granted_at' => now(),
]);

// The organization admin, not the installation admin, issues the token.
$token = app(LockerProvisioningService::class)->restart($lockerBank, $organizationAdmin);

$lockerBank->refresh();
$compartment->refresh();

// Issuing a token goes through the real provisioning reset, which marks the
// bank offline until a heartbeat arrives. The door has not been reported yet.
if (
    $lockerBank->provisioning_token_hmac === null
    || $compartment->door_state->value !== 'unknown'
    || $lockerBank->connection_status !== 'offline'
) {
    fwrite(STDERR, sprintf(
        "Seed left the bank in an unexpected state (token=%s door=%s connection=%s).\n",
        $lockerBank->provisioning_token_hmac === null ? 'missing' : 'set',
        $compartment->door_state->value,
        (string) $lockerBank->connection_status,
    ));
    exit(1);
}

$fixture = [
    'api_base' => $apiBase,
    'broker_url' => $brokerUrl,
    'mosq_secret' => (string) config('mqtt-client.webhooks.pass'),
    'provisioning_username' => (string) config('mqtt-client.system.provisioning_username'),
    'provisioning_password' => (string) config('mqtt-client.system.provisioning_password'),
    'backend_username' => (string) config('mqtt-client.system.backend_username'),
    'backend_password' => (string) config('mqtt-client.system.backend_password'),
    'email' => $email,
    'password' => $password,
    'compartment_id' => (string) $compartment->id,
    'locker_bank_id' => (string) $lockerBank->id,
    'organization_id' => $organization->id,
    'provisioning_token' => $token,
];

file_put_contents(
    $fixturePath,
    json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
);

fwrite(STDERR, "seeded locker bank {$lockerBank->id} compartment {$compartment->id}\n");
