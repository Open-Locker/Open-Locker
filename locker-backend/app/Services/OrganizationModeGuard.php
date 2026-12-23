<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\MultiOrganizationModeOffException;
use App\Models\Organization;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-organization mode is one-way (ADR-0067 decision 21): with more than
 * one organization, no serving process starts while the mode is off.
 *
 * The check runs when a process starts, not in each web request. PHP-FPM has
 * no artisan command, so docker/entrypoint.d/60-organization-mode.sh runs
 * `organizations:check-mode` before the web server starts.
 */
class OrganizationModeGuard
{
    /**
     * Commands that serve requests, jobs or messages. All other commands stay
     * available, because the operator needs them to install and to recover.
     */
    public const SERVING_COMMANDS = [
        'mqtt:listen',
        'queue:listen',
        'queue:work',
        'reverb:start',
        'schedule:run',
        'schedule:work',
        'serve',
    ];

    public function handle(CommandStarting $event): void
    {
        if (in_array($event->command, self::SERVING_COMMANDS, true)) {
            $this->ensureAllowed();
        }
    }

    /**
     * A database error is not caught: a process that cannot do the check must
     * not start, or it could serve in the forbidden state later.
     *
     * @throws MultiOrganizationModeOffException
     */
    public function ensureAllowed(): void
    {
        if (config('organizations.multi_organization') || ! Schema::hasTable('organizations')) {
            return;
        }

        $count = Organization::query()->count();

        if ($count > 1) {
            throw new MultiOrganizationModeOffException($count);
        }
    }
}
