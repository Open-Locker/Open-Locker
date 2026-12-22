<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use App\Models\CompartmentAccess;
use App\Models\GroupCompartmentAccess;
use App\Models\UserGroupCompartmentAccess;
use PHPUnit\Architecture\ArchitectureAsserts;
use PHPUnit\Framework\TestCase;

/**
 * A stored grant does not always give access. The user must also be a member
 * of the organization of the compartment (ADR-0067 decision 4), and the
 * database does not enforce that. Access decisions therefore read the grant
 * tables only through CompartmentAccessService, which checks the membership.
 *
 * The test checks the classes in App\. Migrations, factories, seeders and
 * tests are outside App\ and may use the grant tables.
 */
class GrantReadBoundaryTest extends TestCase
{
    use ArchitectureAsserts;

    private const GRANT_MODELS = [
        CompartmentAccess::class,
        GroupCompartmentAccess::class,
        UserGroupCompartmentAccess::class,
    ];

    private const GRANT_TABLES = '/[\'"](?:user_group_compartment_accesses|group_compartment_accesses|compartment_accesses|group_user)[\'".]/';

    /**
     * Classes that may read the grant tables: the services that decide or
     * change access, and the relation managers that only list grants.
     */
    private const ALLOWED_CLASSES = [
        'App\\Services\\CompartmentAccessService',
        'App\\Services\\GroupAccessService',
        'App\\Services\\CompartmentStatusBroadcastService',
        'App\\Filament\\Resources\\CompartmentResource\\RelationManagers\\GroupAccessesRelationManager',
        'App\\Filament\\Resources\\CompartmentResource\\RelationManagers\\UserAccessesRelationManager',
        'App\\Filament\\Resources\\GroupResource\\RelationManagers\\CompartmentAccessesRelationManager',
        'App\\Filament\\Resources\\UserResource\\RelationManagers\\CompartmentAccessesRelationManager',
    ];

    private const ALLOWED_NAMESPACES = [
        'App\\Aggregates\\',
        'App\\Models\\',
        'App\\Projectors\\',
    ];

    public function test_only_allowed_classes_read_the_grant_tables(): void
    {
        $violations = [];

        foreach ($this->layer()->leaveByNameStart('App\\') as $object) {
            if ($this->isAllowed($object->name)) {
                continue;
            }

            foreach ($object->uses as $use) {
                if (in_array($use, self::GRANT_MODELS, true)) {
                    $violations[] = "$object->name <- $use";
                }
            }

            if (preg_match(self::GRANT_TABLES, (string) file_get_contents($object->path), $match) === 1) {
                $violations[] = "$object->name <- table $match[0]";
            }
        }

        $this->assertSame(
            [],
            $violations,
            'Decide access through CompartmentAccessService (use CompartmentAccessService::hasActiveAccess or '
            .'accessibleLockerBanksFor). It also checks the organization membership.',
        );
    }

    private function isAllowed(string $className): bool
    {
        if (in_array($className, self::ALLOWED_CLASSES, true)) {
            return true;
        }

        foreach (self::ALLOWED_NAMESPACES as $namespace) {
            if (str_starts_with($className, $namespace)) {
                return true;
            }
        }

        return false;
    }
}
