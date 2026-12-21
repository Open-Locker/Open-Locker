<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Organization;
use App\Services\OrganizationContext;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-0067 decision 17: copies the Filament tenant into the organization
 * context, so services and permission checks act in that organization.
 */
class SetOrganizationContext
{
    public function __construct(private readonly OrganizationContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenant = Filament::getTenant();

        $this->context->set($tenant instanceof Organization ? $tenant : null);

        return $next($request);
    }
}
