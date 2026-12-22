<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Services\OrganizationContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * ADR-0067 decision 17: the admin panel shows only the records of the
 * tenant. Filament's automatic scoping is off (decision 16), so each resource,
 * relation manager and picker applies this scope itself.
 *
 * The organization is the Filament tenant. Without a tenant, it is the
 * organization of OrganizationContext, which falls back to the default
 * organization. A query is never left unscoped.
 */
final class TenantScope
{
    public static function organizationId(): int
    {
        return (int) app(OrganizationContext::class)->require()->getKey();
    }

    /**
     * Only rows whose organization column is the tenant.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function apply(Builder $query, string $column = 'organization_id'): Builder
    {
        return $query->where($query->qualifyColumn($column), self::organizationId());
    }
}
