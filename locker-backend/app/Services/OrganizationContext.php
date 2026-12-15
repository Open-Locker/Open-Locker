<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\MissingOrganizationContextException;
use App\Models\Organization;
use Filament\Facades\Filament;

/**
 * The organization the current admin-panel request or CLI command acts in
 * (ADR-0067 decision 11). The admin panel sets it from the Filament tenant;
 * everywhere else it is the default organization. Projectors must never read
 * it. Bound as a scoped service, so it lives for one request or job.
 */
class OrganizationContext
{
    private ?Organization $organization = null;

    public function set(?Organization $organization): void
    {
        $this->organization = $organization;
    }

    /**
     * The organization set by the admin panel or a command, or null. Unlike
     * current(), this never falls back to the default organization.
     */
    public function explicit(): ?Organization
    {
        if ($this->organization !== null) {
            return $this->organization;
        }

        // Livewire updates of a panel page identify the tenant again.
        $tenant = Filament::getTenant();

        return $tenant instanceof Organization ? $tenant : null;
    }

    public function current(): ?Organization
    {
        return $this->explicit()
            ?? Organization::query()->where('slug', Organization::DEFAULT_SLUG)->first();
    }

    /**
     * @throws MissingOrganizationContextException
     */
    public function require(): Organization
    {
        return $this->current() ?? throw new MissingOrganizationContextException;
    }
}
