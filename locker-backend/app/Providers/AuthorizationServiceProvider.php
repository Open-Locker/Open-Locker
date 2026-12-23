<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\OrganizationRole;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Compartment;
use App\Models\Group;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Services\OrganizationContext;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Wires capability-based authorization into Laravel's Gate:
 *
 * - `platform_admin` is the super-role: it passes every check unconditionally, so
 *   "platform admin is a strict superset" holds independent of static catalog bindings.
 * - Any ability that is a Permission enum value resolves to `$user->hasPermission()`.
 * - ADR-0067 decision 10: an organization admin also holds the permissions of
 *   {@see OrganizationRole::Admin} inside its own organization. The
 *   organization is the one of the resource when one is passed, else the one
 *   the admin panel set (decision 11), else none.
 * - Other abilities fall through (return null) to normal Gates/Policies.
 *
 * This makes `$user->can('compartment.open')`, `@can`, `authorize()` and
 * `can:` middleware all work with no extra glue.
 */
class AuthorizationServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::before(function (User $user, string $ability, array $arguments): ?bool {
            if ($user->hasRole(Role::PlatformAdmin->value)) {
                return true;
            }

            $permission = Permission::tryFrom($ability);

            if ($permission === null) {
                return null;
            }

            if ($user->hasPermission($permission)) {
                return true;
            }

            if (! in_array($permission, OrganizationRole::Admin->permissions(), true)) {
                return false;
            }

            $organizationId = $this->organizationIdFor($arguments);

            return $organizationId !== null && $user->isAdminOfOrganization($organizationId);
        });
    }

    /**
     * @param  array<int|string, mixed>  $arguments
     */
    private function organizationIdFor(array $arguments): ?int
    {
        foreach ($arguments as $argument) {
            if ($argument instanceof LockerBank || $argument instanceof Compartment || $argument instanceof Group) {
                return (int) $argument->organization_id;
            }

            if ($argument instanceof Organization) {
                return (int) $argument->getKey();
            }
        }

        $organization = $this->app->make(OrganizationContext::class)->explicit();

        return $organization === null ? null : (int) $organization->getKey();
    }
}
