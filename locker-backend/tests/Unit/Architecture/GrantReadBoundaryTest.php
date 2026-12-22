<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use App\Models\CompartmentAccess;
use App\Models\GroupCompartmentAccess;
use App\Models\UserGroupCompartmentAccess;
use PHPUnit\Architecture\ArchitectureAsserts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A stored grant does not always give access. The user must also be a member
 * of the organization of the compartment (ADR-0067 decision 4), and the
 * database does not enforce that. Access decisions therefore read the grant
 * tables only through CompartmentAccessService, which checks the membership.
 *
 * The grant tables are compartment_accesses, group_compartment_accesses,
 * user_group_compartment_accesses and group_user. The test checks the
 * classes in App\. Migrations, factories, seeders and tests are outside
 * App\ and may use the grant tables.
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
        'App\\Filament\\Resources\\CompartmentResource\\RelationManagers\\GroupAccessesRelationManager',
        'App\\Filament\\Resources\\CompartmentResource\\RelationManagers\\UserAccessesRelationManager',
        'App\\Filament\\Resources\\GroupResource\\RelationManagers\\CompartmentAccessesRelationManager',
        'App\\Filament\\Resources\\UserResource\\RelationManagers\\CompartmentAccessesRelationManager',
    ];

    private const GRANT_RELATIONS = 'accesses|activeAccesses|userGroupAccesses|groupAccesses|compartmentAccesses|activeCompartmentAccesses|activeGroups|activeMembers|members|activeGroupAccesses|groups';

    /**
     * Classes that may also use the grant relations of the models: the
     * classes above, and admin views that only list or count grants or warn
     * about them.
     */
    private const ALLOWED_RELATION_CLASSES = [
        'App\\Filament\\Resources\\CompartmentResource',
        'App\\Filament\\Resources\\GroupResource',
        'App\\Filament\\Resources\\GroupResource\\RelationManagers\\MembersRelationManager',
        'App\\Filament\\Resources\\UserResource\\RelationManagers\\GroupMembershipsRelationManager',
        // Reads activeGroupAccesses only for the warning that another group
        // already has the compartment.
        'App\\Filament\\Support\\AccessPickerOptions',
    ];

    /**
     * String values that look like a relation path but are not one.
     */
    private const NOT_RELATION_LITERALS = [
        "'groups.manage'", // Permission::GroupsManage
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

        $this->assertNoViolations($violations);
    }

    /**
     * Relations such as $compartment->activeAccesses() read the same tables
     * without naming a model or a table. The test finds the relation as a
     * method call (->name( or ->name) or as a string ('name' in withCount,
     * whereHas or with), also inside a dotted path ('compartments.accesses').
     */
    public function test_only_allowed_classes_use_the_grant_relations(): void
    {
        $violations = [];

        foreach ($this->layer()->leaveByNameStart('App\\') as $object) {
            if ($this->isAllowed($object->name) || in_array($object->name, self::ALLOWED_RELATION_CLASSES, true)) {
                continue;
            }

            $relationRead = self::relationReadIn((string) file_get_contents($object->path));
            if ($relationRead !== null) {
                $violations[] = "$object->name <- relation $relationRead";
            }
        }

        $this->assertNoViolations($violations);
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function relationSources(): iterable
    {
        yield 'method call' => ['$user->groups()->exists()', true];
        yield 'property' => ['$compartment->activeAccesses', true];
        yield 'whereHas' => ["User::query()->whereHas('groups')", true];
        yield 'load' => ["\$user->load('groups')", true];
        yield 'dotted path' => ["LockerBank::query()->whereHas('compartments.accesses')", true];
        yield 'column list' => ["User::query()->with('groups:id,name')", true];
        yield 'alias' => ["User::query()->withCount('groups as group_count')", true];
        yield 'upper case alias' => ["User::query()->withCount('groups AS group_count')", true];
        yield 'permission value' => ["case GroupsManage = 'groups.manage';", false];
        yield 'Filament table groups' => ['$table->groups([Group::make(\'lockerBank.name\')])', false];
        yield 'static picker builder' => ['AccessPickerOptions::groups($query)', false];
    }

    #[DataProvider('relationSources')]
    public function test_the_relation_check_finds_each_form_of_a_relation_read(string $source, bool $isRead): void
    {
        $this->assertSame($isRead, self::relationReadIn($source) !== null, $source);
    }

    /**
     * The first grant relation read in the source, or null.
     *
     * A method call is ->name( or ->name, but not ->name([, the form of
     * Filament's Table::groups([...]). A string is 'name', also in a dotted
     * path ('compartments.accesses'), with a column list ('groups:id,name')
     * or with an alias ('groups as group_count').
     */
    private static function relationReadIn(string $source): ?string
    {
        $source = str_replace(self::NOT_RELATION_LITERALS, '', $source);
        $relations = '(?:'.self::GRANT_RELATIONS.')';
        $pattern = '/->'.$relations.'\b(?!\s*\(\s*\[)'
            .'|[\'"](?:\w+\.)*'.$relations.'(?:\.\w+)*(?::[\w,\s]*|\s+(?i:as)\s+\w+)?[\'"]/';

        return preg_match($pattern, $source, $match) === 1 ? $match[0] : null;
    }

    /**
     * @param  list<string>  $violations
     */
    private function assertNoViolations(array $violations): void
    {
        $this->assertSame(
            [],
            $violations,
            'Decide access through CompartmentAccessService (use CompartmentAccessService::hasActiveAccess, '
            .'accessibleLockerBanksFor or userIdsWithActiveAccess). It also checks the organization membership.',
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
