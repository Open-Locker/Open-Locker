<?php

declare(strict_types=1);

/**
 * One member change in its own process, for OrganizationMemberProcessTest.
 * Usage: php member-change-process.php <change> <actor id> <organization id> <target id> [<compartment id>]
 * Prints "done", "refused" or the class of an unexpected exception.
 */

use App\Exceptions\OrganizationMismatchException;
use App\Models\Compartment;
use App\Models\Organization;
use App\Models\User;
use App\Services\CompartmentAccessService;
use App\Services\UserAdministrationService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config()->set('organizations.multi_organization', true);

[, $change, $actorId, $organizationId, $targetId] = $argv;
$actor = User::query()->findOrFail((int) $actorId);
$organization = Organization::query()->findOrFail((int) $organizationId);
$target = User::query()->findOrFail((int) $targetId);
$administration = app(UserAdministrationService::class);

try {
    match ($change) {
        'remove' => $administration->removeMembers($actor, $organization, [$target]),
        'grant' => app(CompartmentAccessService::class)->grantAccess($target, Compartment::query()->findOrFail($argv[5]), actor: $actor),
    };
    echo 'done';
} catch (OrganizationMismatchException) {
    echo 'refused';
} catch (Throwable $exception) {
    echo $exception::class.': '.$exception->getMessage();
}
