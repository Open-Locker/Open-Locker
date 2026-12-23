<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a serving process starts with multi-organization mode off and
 * more than one organization in the database (ADR-0067 decision 21).
 */
class MultiOrganizationModeOffException extends RuntimeException
{
    public function __construct(int $organizationCount)
    {
        parent::__construct(sprintf(
            'Open-Locker does not start: the database has %d organizations, but multi-organization mode is off. '
            .'You cannot turn this mode off while more than one organization exists. '
            .'Set MULTI_ORGANIZATION=true in the environment. '
            .'Then recreate the containers with `docker compose up -d` (`docker compose restart` keeps the old value), '
            .'or, without Docker, run `php artisan config:clear` and start the process again.',
            $organizationCount,
        ));
    }
}
