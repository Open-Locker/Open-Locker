<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\MultiOrganizationModeOffException;
use App\Services\OrganizationModeGuard;
use Illuminate\Console\Command;

/**
 * The container entrypoint runs this command before the web server starts.
 */
class CheckOrganizationMode extends Command
{
    /** @var string */
    protected $signature = 'organizations:check-mode';

    /** @var string */
    protected $description = 'Fail when more than one organization exists and multi-organization mode is off.';

    public function handle(OrganizationModeGuard $guard): int
    {
        try {
            $guard->ensureAllowed();
        } catch (MultiOrganizationModeOffException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
