<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\OrganizationRole;
use App\Models\Organization;
use App\Models\User;
use App\Services\OrganizationMembershipService;
use Filament\Facades\Filament;

trait MakesManagers
{
    /**
     * A manager of the default organization. The panel acts in that
     * organization, as on an installation with one organization.
     */
    protected function makeManager(): User
    {
        $default = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
        Filament::setTenant($default, isQuiet: true);

        return $this->makeManagerOf($default);
    }

    /**
     * Gives the user, or a new user without another organization, the manager
     * role of the organization.
     */
    protected function makeManagerOf(Organization $organization, ?User $user = null): User
    {
        $user ??= User::factory()->withoutOrganization()->create();
        $memberships = app(OrganizationMembershipService::class);
        $memberships->addMember($organization, $user);
        $memberships->changeRole($organization, $user, OrganizationRole::Manager);

        return $user;
    }
}
