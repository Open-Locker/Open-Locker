<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use App\Console\Commands\CreateFirstAdmin;
use App\Console\Commands\UpgradePlatformAdmins;
use App\Enums\Role;
use App\Models\Organization;
use App\Models\User;
use App\Projectors\OrganizationMembershipProjector;
use App\Projectors\UserRoleProjector;
use App\Services\OrganizationRoles;
use App\Services\UserAdministrationService;
use PHPUnit\Architecture\ArchitectureAsserts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * ADR-0067 decision 12: OrganizationRoles is the only reader of roles. A role
 * query elsewhere can forget the organization and give data to the people of
 * another one. The test checks the classes in App\. Migrations, seeders and
 * tests are outside App\ and may read the tables.
 */
class RoleReadBoundaryTest extends TestCase
{
    use ArchitectureAsserts;

    /**
     * Each class with the reason why it may name the role tables.
     */
    private const ALLOWED_CLASSES = [
        OrganizationRoles::class => 'the one reader of roles',
        UserRoleProjector::class => 'writes the user_roles read model',
        OrganizationMembershipProjector::class => 'writes the organization_user read model',
    ];

    /**
     * Code that names a role table or relation but reads no role from it.
     */
    private const NOT_A_READ = [
        // The relation definitions.
        User::class => ['$this->hasMany(UserRole::class)', "\$this->belongsToMany(Organization::class, 'organization_user')"],
        Organization::class => ["\$this->belongsToMany(User::class, 'organization_user')"],
        // Panel tables load the relation for the role badges; OrganizationRoles reads it.
        'App\\Filament\\Resources\\UserResource' => ["\$query->with(['userRoles', "],
        'App\\Filament\\Resources\\GroupResource\\RelationManagers\\MembersRelationManager' => ["\$query->with(['userRoles', "],
        // Drops the loaded relation after a role change.
        'App\\Services\\UserAdministrationService' => ["\$target->unsetRelation('userRoles')"],
    ];

    public function test_only_the_role_service_reads_roles(): void
    {
        $violations = [];

        foreach ($this->layer()->leaveByNameStart('App\\') as $object) {
            if (isset(self::ALLOWED_CLASSES[$object->name])) {
                continue;
            }

            $read = self::roleReadIn((string) file_get_contents($object->path), self::NOT_A_READ[$object->name] ?? []);
            if ($read !== null) {
                $violations[] = "$object->name <- $read";
            }
        }

        $this->assertSame([], $violations, 'Read roles through '.OrganizationRoles::class.' (ADR-0067 decision 12).');
    }

    /**
     * The global `admin` role from before #485 is deprecated. It stays stored
     * for a rollback and gives no rights, so nobody may grant or check it.
     * changeRole removes it, and OrganizationRoles finds the admins that still
     * wait for the upgrade.
     */
    public function test_only_the_allowed_classes_name_the_deprecated_admin_role(): void
    {
        $users = [];

        foreach ($this->layer()->leaveByNameStart('App\\') as $object) {
            if ($object->name !== Role::class && self::namesDeprecatedAdminRole((string) file_get_contents($object->path))) {
                $users[] = $object->name;
            }
        }

        $this->assertEqualsCanonicalizing([OrganizationRoles::class, UserAdministrationService::class], $users, 'Use Role::PlatformAdmin. Role::LEGACY_ADMIN is deprecated (ADR-0067).');
    }

    /**
     * Remove the command, the guard in first-admin:create and
     * Role::LEGACY_ADMIN together.
     */
    public function test_only_two_commands_ask_for_the_admins_that_wait_for_the_upgrade(): void
    {
        $callers = [];

        foreach ($this->layer()->leaveByNameStart('App\\') as $object) {
            if (str_contains((string) file_get_contents($object->path), '->deprecatedAdminIds(')) {
                $callers[] = $object->name;
            }
        }

        $this->assertEqualsCanonicalizing([CreateFirstAdmin::class, UpgradePlatformAdmins::class], $callers);
    }

    public function test_the_deprecated_role_check_finds_the_constant_and_the_value(): void
    {
        $this->assertTrue(self::namesDeprecatedAdminRole('$user->hasRole(Role::LEGACY_ADMIN)'));
        $this->assertTrue(self::namesDeprecatedAdminRole("\$user->hasRole('admin')"));
        $this->assertTrue(self::namesDeprecatedAdminRole("\$aggregate->grantRole(\$user->id, 'admin', null, now())"));
        $this->assertTrue(self::namesDeprecatedAdminRole('$user->hasRole(OrganizationRole::Admin->value)'));
        $this->assertTrue(self::namesDeprecatedAdminRole("in_array('admin', \$user->roleNames(), true)"));
        $this->assertTrue(self::namesDeprecatedAdminRole('in_array(OrganizationRole::Admin->value, $user->roleNames(), true)'));
        $this->assertTrue(self::namesDeprecatedAdminRole("in_array('admin', \$roles->installationRoleNamesOf(\$user), true)"));
        $this->assertTrue(self::namesDeprecatedAdminRole("collect(\$user->roleNames())->contains('admin')"));
        $this->assertFalse(self::namesDeprecatedAdminRole('$memberships->changeRole($organization, $user, OrganizationRole::Admin)'));
        $this->assertFalse(self::namesDeprecatedAdminRole("\$names = \$user->roleNames(); \$panel = Filament::getPanel('admin')"));
        $this->assertFalse(self::namesDeprecatedAdminRole('$user->hasRole(Role::PlatformAdmin->value)'));
        $this->assertFalse(self::namesDeprecatedAdminRole("Filament::getPanel('admin')"));
    }

    private static function namesDeprecatedAdminRole(string $source): bool
    {
        // OrganizationRole::Admin has the same value `admin`.
        $value = '(?:[\'"]admin[\'"]|\bOrganizationRole::Admin\b)';

        return preg_match('/\bLEGACY_ADMIN\b'
            .'|\b(?:hasRole|grantRole|revokeRole|roleNames|installationRoleNamesOf)\([^;]*'.$value
            .'|'.$value.'[^;]*\b(?:roleNames|installationRoleNamesOf)\(/', $source) === 1;
    }

    /**
     * An entry that matches nothing is a leftover that could hide a new read.
     */
    public function test_each_exception_is_still_in_use(): void
    {
        foreach (self::NOT_A_READ as $class => $snippets) {
            $path = dirname(__DIR__, 3).'/app/'.str_replace(['App\\', '\\'], ['', '/'], $class).'.php';
            foreach ($snippets as $snippet) {
                $this->assertStringContainsString($snippet, (string) file_get_contents($path), $class);
            }
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function sources(): iterable
    {
        yield 'model query' => ["UserRole::query()->where('role', 'admin')", true];
        yield 'model where' => ["UserRole::where('role', 'admin')", true];
        yield 'fully qualified model' => ['\\App\\Models\\UserRole::query()', true];
        yield 'aliased model' => ['use App\\Models\\UserRole as Role;', true];
        yield 'model class name' => ['app(UserRole::class)->newQuery()', true];
        yield 'new model' => ['(new UserRole)->newQuery()', true];
        yield 'injected model' => ['public function __construct(private UserRole $roles) {}', true];
        yield 'table' => ["DB::table('user_roles')", true];
        yield 'table column' => ["->join('users', 'users.id', '=', 'user_roles.user_id')", true];
        yield 'raw SQL' => ['DB::select("select user_id from user_roles")', true];
        yield 'relation' => ['$user->userRoles()->exists()', true];
        yield 'loaded relation' => ['$user->userRoles->pluck(\'role\')', true];
        yield 'whereHas' => ["User::query()->whereHas('userRoles')", true];
        yield 'dotted path' => ["Organization::query()->whereHas('members.userRoles')", true];
        yield 'membership role table' => ["DB::table('organization_user')->where('role', 'admin')", true];
        yield 'membership role column' => ["->where('organization_user.role', 'admin')", true];
        yield 'membership role through the relation' => ["\$organization->members()->wherePivot('role', 'admin')", true];
        yield 'aliased membership table' => ['DB::table("organization_user as ou")->where("ou.role", "admin")', true];
        yield 'membership raw SQL' => ['DB::select("select user_id from organization_user where role = ?")', true];
        yield 'pivot property' => ['$user->organizations->first()->pivot->role', true];
        yield 'nullsafe pivot property' => ['$user->organizations->first()?->pivot?->role', true];
        yield 'pivot attribute' => ["\$organization->pivot->getAttribute('role')", true];
        yield 'pivot relation value' => ["\$organization->getRelationValue('pivot')?->getAttribute('role')", true];
        yield 'pivot array access' => ["\$organization->pivot['role']", true];
        yield 'plucked pivot role' => ["\$user->organizations->pluck('pivot.role')", true];
        yield 'plucked role' => ["\$user->organizations()->pluck('role')", true];
        yield 'role on the relation' => ["\$user->organizations()->where('role', 'admin')", true];
        yield 'role in whereHas' => ["User::query()->whereHas('organizations', fn (\$query) => \$query->where('role', 'admin'))", true];
        yield 'membership relation without a role' => ["\$user->organizations()->where('slug', 'default')", false];
        yield 'role aggregate' => ['UserRoleAggregate::retrieve($uuid)', false];
        yield 'role event' => ["'UserRoleGranted' => __('granted')", false];
        yield 'membership without a role' => ["->whereColumn('organization_user.user_id', 'users.id')", false];
    }

    #[DataProvider('sources')]
    public function test_the_check_finds_each_form_of_a_role_read(string $source, bool $isRead): void
    {
        $this->assertSame($isRead, self::roleReadIn($source) !== null, $source);
    }

    /**
     * The first role read in the source, or null. Comments do not count.
     *
     * @param  list<string>  $notARead
     */
    private static function roleReadIn(string $source, array $notARead = []): ?string
    {
        $code = '';
        foreach (token_get_all(str_starts_with($source, '<?php') ? $source : '<?php '.$source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        // An import alone is not a read; an alias would hide one.
        $code = (string) preg_replace('/^use App\\\\Models\\\\UserRole;$/m', '', $code);
        $code = str_replace($notARead, '', $code);

        $pattern = '/\bUserRole\b(?!;?\s*extends)'
            .'|\buser_roles\b(?!:)'
            .'|\buserRoles\b(?!\(\): HasMany)'
            .'|\borganization_user\b(?!\.(?:user_id|organization_id)\b)'
            .'|\bpivot(?:[\'"]\))?(?:\??->(?:role\b|getAttribute\(\s*[\'"]role[\'"])|\[[\'"]role[\'"]\]|\.role\b)'
            .'|wherePivot\w*\(\s*[\'"]role[\'"]'
            // A where on the role, or a pluck of it, in the same statement as a membership relation.
            .'|\b(?:organizations|members)\b[^;]*->(?:\w*[wW]here\w*|pluck)\(\s*[\'"](?:\w+\.)?role[\'"]/';

        return preg_match($pattern, $code, $match) === 1 ? $match[0] : null;
    }
}
