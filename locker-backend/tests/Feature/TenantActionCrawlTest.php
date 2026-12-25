<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrganizationRole;
use App\Exceptions\OrganizationMismatchException;
use App\Models\Compartment;
use App\Models\Group;
use App\Models\Organization;
use App\Models\User;
use App\Services\OrganizationMembershipService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PhpMqtt\Client\Facades\MQTT;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Fakes\FakeMqttClient;
use Tests\Support\CreatesOrganizationRecords;
use Tests\TestCase;

/**
 * Crawls every page and every action of the admin panel as the
 * organization admin and as the manager of B, and tries it on a record of organization A
 * (ADR-0067 decision 17). The pages and actions come from the panel
 * registration, so a new page or action is covered without a change here.
 *
 * - A page of a record of A gives 404 or 403. A page under tenant A gives 404.
 * - A table row or bulk action cannot find a record of A, and a call with
 *   the record of A changes nothing.
 * - A header action with a record picker (a field that ends in `_id` or
 *   `_ids`) refuses a record of A and changes nothing.
 *
 * Each check also runs with a record of B, so that a broken fixture or a
 * broken call cannot make the crawl pass by finding nothing. The table must
 * find the record of B. For each kind of action (row, bulk, header with
 * record ids), at least one call with B must change something. The call
 * with B runs in a transaction that is rolled back.
 */
class TenantActionCrawlTest extends TestCase
{
    use CreatesOrganizationRecords;
    use RefreshDatabase;

    /**
     * Actions that take no record and no record id, so a record of A cannot
     * reach them. Key: "<class below App\\Filament\\Resources>::<action>". A new
     * action of this kind fails the crawl until it is listed here.
     */
    private const WITHOUT_RECORD_INPUT = [
        'GroupResource\\Pages\\ListGroups::create' => 'Opens the create page, which the page crawl covers.',
        'LockerBankResource\\Pages\\ListLockerBanks::create' => 'Opens the create page, which the page crawl covers.',
        'UserResource\\Pages\\ListUsers::create' => 'Opens the create page, which the page crawl covers.',
        'LockerBankResource\\RelationManagers\\CompartmentsRelationManager::sendConfigToClient' => 'Acts only on the owner locker bank, which the page crawl covers.',
        'LockerBankResource\\RelationManagers\\CompartmentsRelationManager::create' => 'Creates a compartment in the owner locker bank, which the page crawl covers.',
    ];

    /**
     * Fields of a header action form that take record ids, and the model of
     * the ids. A new id field fails the crawl until it is listed here.
     *
     * @var array<string, class-string<Model>>
     */
    private const RECORD_ID_FIELDS = [
        'compartment_ids' => Compartment::class,
        'group_ids' => Group::class,
        'user_ids' => User::class,
    ];

    /**
     * Fields that end in `_id` but take no record id.
     */
    private const NOT_RECORD_ID_FIELDS = [
        'slave_id' => 'The RS485 address of a lock board, not a record.',
    ];

    private Organization $organizationA;

    private Organization $organizationB;

    private User $actor;

    private FakeMqttClient $mqtt;

    /**
     * What the crawl checked, for a reader of a failed run.
     *
     * @var list<string>
     */
    protected array $covered = [];

    /**
     * Per kind of action: the calls with a record of A, and the calls with a
     * record of B that changed something.
     *
     * @var array<string, array{withA: int, changedWithB: int}>
     */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('organizations.multi_organization', true);
        Filament::setCurrentPanel('admin');
        Notification::fake();
        Queue::fake();
        $this->mqtt = new FakeMqttClient;
        MQTT::shouldReceive('connection')->andReturn($this->mqtt);

        $this->organizationA = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
        $this->organizationB = Organization::query()->create(['name' => 'Stadtwerke', 'slug' => 'stadtwerke']);

        $this->actor = User::factory()->withoutOrganization()->create();
    }

    /**
     * @return iterable<string, array{0: OrganizationRole}>
     */
    public static function roles(): iterable
    {
        yield 'organization admin' => [OrganizationRole::Admin];
        yield 'manager' => [OrganizationRole::Manager];
    }

    /**
     * A manager of B is also a plain member of A, which gives no panel right.
     */
    private function actAs(OrganizationRole $role): void
    {
        app(OrganizationMembershipService::class)->addMember($this->organizationB, $this->actor, null, $role);

        if ($role === OrganizationRole::Manager) {
            app(OrganizationMembershipService::class)->addMember($this->organizationA, $this->actor);
        }
    }

    #[DataProvider('roles')]
    public function test_every_page_hides_records_and_tenants_of_another_organization(OrganizationRole $role): void
    {
        $this->actAs($role);
        $opened = 0;

        foreach ($this->resources() as $resource) {
            foreach ($resource::getPages() as $name => $registration) {
                $page = $registration->getPage();
                $label = $this->label($page);

                if (! $this->takesRecord($resource, $name)) {
                    $this->assertSame(404, $this->pageStatus($resource, $name, [], $this->organizationA), "$label opens under tenant A.");
                    $control = $this->pageStatus($resource, $name, [], $this->organizationB);
                    $this->assertContains($control, [200, 403], "$label under tenant B gives $control.");
                    $this->covered[] = "page $label";

                    if ($control === 200) {
                        $opened++;
                        $this->assertNoRecordIdInForm($label, $this->livewire($page, []));
                    }

                    continue;
                }

                $model = $resource::getModel();
                $recordOfA = $this->recordIn($model, $this->organizationA);
                $recordOfB = $this->recordIn($model, $this->organizationB);

                $this->assertContains($this->pageStatus($resource, $name, ['record' => $recordOfA], $this->organizationB), [403, 404], "$label opens a record of A.");
                $control = $this->pageStatus($resource, $name, ['record' => $recordOfB], $this->organizationB);
                $this->assertContains($control, [200, 403], "$label of a record of B gives $control.");
                $this->covered[] = "page $label";

                if ($control === 200) {
                    $opened++;
                    $mount = fn (): Testable => $this->livewire($page, ['record' => $recordOfB->getKey()]);
                    $this->assertNoRecordIdInForm($label, $mount());
                    $this->crawlActionsWithoutRecord($mount, $this->pageHeaderActionNames($mount), [], boundToRecord: true);
                }
            }
        }

        $this->assertGreaterThan(0, $opened, 'The organization admin opened no page, so the crawl checked nothing.');
    }

    #[DataProvider('roles')]
    public function test_no_list_action_reaches_a_record_of_another_organization(OrganizationRole $role): void
    {
        $this->actAs($role);
        $exercised = 0;

        foreach ($this->resources() as $resource) {
            foreach ($resource::getPages() as $name => $registration) {
                $page = $registration->getPage();

                if (! is_subclass_of($page, ListRecords::class)) {
                    continue;
                }

                if ($this->pageStatus($resource, $name, [], $this->organizationB) !== 200) {
                    $this->covered[] = $this->label($page).' (no access, behind the page check)';

                    continue;
                }

                $model = $resource::getModel();
                $recordOfA = $this->recordIn($model, $this->organizationA);
                $recordOfB = $this->recordIn($model, $this->organizationB);

                $mount = fn (): Testable => $this->livewire($page, []);
                $exercised += $this->crawlTable($mount, $recordOfA, $recordOfB);
                $exercised += $this->crawlActionsWithoutRecord($mount, $this->pageHeaderActionNames($mount), [], boundToRecord: false);
            }
        }

        $this->assertGreaterThan(0, $exercised, 'The crawl called no list action.');
        $this->assertEachKindChangedWithB();
    }

    #[DataProvider('roles')]
    public function test_no_relation_manager_action_reaches_a_record_of_another_organization(OrganizationRole $role): void
    {
        $this->actAs($role);
        $exercised = 0;

        foreach ($this->resources() as $resource) {
            $recordPage = $this->recordPage($resource);

            foreach ($resource::getRelations() as $relationManager) {
                $this->assertIsString($relationManager, "$resource has a relation group. Teach the crawl to open it.");
                $this->assertNotNull($recordPage, "$resource has a relation manager but no edit or view page.");

                $owner = $this->recordIn($resource::getModel(), $this->organizationB);
                if ($owner instanceof User) {
                    app(OrganizationMembershipService::class)->addMember($this->organizationA, $owner);
                }

                $related = $owner->{$this->relationshipName($relationManager)}()->getRelated()::class;
                $recordOfA = $this->relatedRecordIn($related, $this->organizationA, $owner);
                $recordOfB = $this->relatedRecordIn($related, $this->organizationB, $owner);

                $mount = fn (): Testable => $this->livewire($relationManager, ['ownerRecord' => $owner->refresh(), 'pageClass' => $recordPage]);
                $exercised += $this->crawlTable($mount, $recordOfA, $recordOfB);
            }
        }

        $this->assertGreaterThan(0, $exercised, 'The crawl called no relation manager action.');
        $this->assertEachKindChangedWithB();
    }

    /**
     * Tries each row, bulk and header action of the table. Row and bulk
     * actions get the record of A; header actions get ids of records of A.
     *
     * @param  callable(): Testable  $mount
     */
    private function crawlTable(callable $mount, Model $recordOfA, Model $recordOfB): int
    {
        /** @var HasTable $livewire */
        $livewire = $mount()->instance();
        $label = $this->label($livewire::class);
        $keyOfA = (string) $recordOfA->getKey();

        $this->assertNotNull($livewire->getTableRecord((string) $recordOfB->getKey()), "$label does not find the record of B, so the crawl would prove nothing.");
        $this->assertNull($livewire->getTableRecord($keyOfA), "$label finds a record of A.");
        $this->covered[] = "$label: record lookup";

        $headerNames = $this->flatNames($livewire->getTable()->getHeaderActions());
        $exercised = 0;

        foreach (array_keys($livewire->getTable()->getFlatActions()) as $name) {
            if (in_array($name, $headerNames, true)) {
                continue;
            }

            $context = ['table' => true, 'recordKey' => $keyOfA];
            $component = $mount();
            $this->attempt(fn () => $component->call('mountAction', $name, [], $context));
            $this->assertSame([], $component->instance()->mountedActions, "$label::$name mounts with a record of A.");

            $this->assertNothingChanges("$label::$name with a record of A", fn () => $this->craftedCalls($mount, $name, $context));
            $this->countCall('row', fn () => $this->craftedCalls($mount, $name, ['table' => true, 'recordKey' => (string) $recordOfB->getKey()]));
            $exercised++;
        }

        foreach (array_keys($livewire->getTable()->getFlatBulkActions()) as $name) {
            $this->assertNothingChanges("$label::$name (bulk) with a record of A", fn () => $this->craftedCalls($mount, $name, ['table' => true, 'bulk' => true], selected: [$keyOfA]));
            $this->countCall('bulk', fn () => $this->craftedCalls($mount, $name, ['table' => true, 'bulk' => true], selected: [(string) $recordOfB->getKey()]));
            $exercised++;
        }

        return $exercised + $this->crawlActionsWithoutRecord($mount, $headerNames, ['table' => true], boundToRecord: false);
    }

    /**
     * Tries each action that takes no record. An action with record id fields
     * gets the ids of records of A. An action without them is safe when it
     * acts on the page record, which the page check covers; any other one
     * must be listed in WITHOUT_RECORD_INPUT.
     *
     * @param  callable(): Testable  $mount
     * @param  list<string>  $names
     * @param  array<string, mixed>  $context
     */
    private function crawlActionsWithoutRecord(callable $mount, array $names, array $context, bool $boundToRecord): int
    {
        $label = $this->label($mount()->instance()::class);
        $exercised = 0;

        foreach ($names as $name) {
            $key = "$label::$name";
            $idFields = $this->recordIdFields($mount, $name, $context);

            if ($idFields === []) {
                if ($boundToRecord) {
                    $this->covered[] = "$key (acts on the page record, behind the page check)";

                    continue;
                }

                $this->assertArrayHasKey($key, self::WITHOUT_RECORD_INPUT, "$key takes no record id. List it with a reason, or teach the crawl its input.");
                $this->covered[] = "$key (excluded: ".self::WITHOUT_RECORD_INPUT[$key].')';

                continue;
            }

            $data = [];
            $dataOfB = [];
            foreach ($idFields as $field) {
                $this->assertArrayHasKey($field, self::RECORD_ID_FIELDS, "$key has the id field $field. Map it to a model.");
                $data[$field] = [(string) $this->recordIn(self::RECORD_ID_FIELDS[$field], $this->organizationA)->getKey()];
                $dataOfB[$field] = [(string) $this->recordIn(self::RECORD_ID_FIELDS[$field], $this->organizationB)->getKey()];
            }

            $this->assertNothingChanges("$key with ids of A", fn () => $this->craftedCalls($mount, $name, $context, $data));
            $this->countCall('header', fn () => $this->craftedCalls($mount, $name, $context, $dataOfB));
            $exercised++;
        }

        return $exercised;
    }

    /**
     * Calls the action as a crafted request could: first through the normal
     * mount, then with a forged mounted action that skips the mount checks.
     * Each refusal is expected; the caller checks that nothing changed.
     *
     * @param  callable(): Testable  $mount
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $data
     * @param  list<string>  $selected
     */
    private function craftedCalls(callable $mount, string $name, array $context, array $data = [], array $selected = []): void
    {
        $this->attempt(function () use ($mount, $name, $context, $data, $selected): void {
            $component = $mount()->set('selectedTableRecords', $selected);
            $component->call('mountAction', $name, [], $context);
            if ($data !== [] && $component->instance()->mountedActions !== []) {
                $component->fillForm($data);
            }
            $component->call('callMountedAction');
        });

        $this->attempt(function () use ($mount, $name, $context, $data, $selected): void {
            $mount()
                ->set('selectedTableRecords', $selected)
                ->set('mountedActions', [['name' => $name, 'arguments' => [], 'context' => $context, 'data' => $data]])
                ->call('callMountedAction');
        });
    }

    /**
     * The form fields of an action that take record ids.
     *
     * @param  callable(): Testable  $mount
     * @param  array<string, mixed>  $context
     * @return list<string>
     */
    private function recordIdFields(callable $mount, string $name, array $context): array
    {
        $component = $mount();
        $this->attempt(fn () => $component->call('mountAction', $name, [], $context));
        $livewire = $component->instance();

        if ($livewire->mountedActions === []) {
            return [];
        }

        $schema = (new ReflectionMethod($livewire, 'getMountedActionSchema'))->invoke($livewire);

        return $schema instanceof Schema ? $this->recordIdFieldsOf($schema) : [];
    }

    /**
     * @return list<string>
     */
    private function recordIdFieldsOf(Schema $schema): array
    {
        $names = array_map(fn (Component $field): string => (string) $field->getName(), array_values($schema->getFlatFields(withHidden: true)));

        return array_values(array_filter($names, fn (string $field): bool => ! array_key_exists($field, self::NOT_RECORD_ID_FIELDS)
            && (str_ends_with($field, '_id') || str_ends_with($field, '_ids'))));
    }

    /**
     * A create or edit form with a record picker needs its own crawl input.
     */
    private function assertNoRecordIdInForm(string $label, Testable $component): void
    {
        $livewire = $component->instance();
        $schema = method_exists($livewire, 'getSchema') ? $livewire->getSchema('form') : null;

        if ($schema instanceof Schema) {
            $this->assertSame([], $this->recordIdFieldsOf($schema), "The form of $label has a record id field. Teach the crawl to fill it with a record of A.");
        }
    }

    /**
     * Runs the attempt and fails if it changed data, sent a notification,
     * queued a job or published an MQTT message. An exception counts as a
     * refusal.
     */
    private function assertNothingChanges(string $case, callable $attempt): void
    {
        Notification::fake();
        Queue::fake();
        $this->mqtt->published = [];
        $before = $this->snapshot();

        $this->attempt($attempt);

        $this->assertSame($before, $this->snapshot(), "$case changed data.");
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
        $this->assertSame([], $this->mqtt->published, "$case published an MQTT message.");
        $this->covered[] = $case;
    }

    /**
     * Runs a call with a record of B in a transaction that is rolled back,
     * and counts it when it changed data, sent a notification, queued a job
     * or published an MQTT message.
     */
    private function countCall(string $kind, callable $attempt): void
    {
        Notification::fake();
        Queue::fake();
        $this->mqtt->published = [];
        $before = $this->snapshot();
        DB::beginTransaction();

        try {
            $this->attempt($attempt);
            $changed = $before !== $this->snapshot()
                || Notification::sentNotifications() !== []
                || Queue::pushedJobs() !== []
                || $this->mqtt->published !== [];
        } finally {
            DB::rollBack();
        }

        $this->calls[$kind] ??= ['withA' => 0, 'changedWithB' => 0];
        $this->calls[$kind]['withA']++;
        $this->calls[$kind]['changedWithB'] += $changed ? 1 : 0;
    }

    private function assertEachKindChangedWithB(): void
    {
        foreach ($this->calls as $kind => $count) {
            $this->assertGreaterThan(0, $count['changedWithB'], "No $kind action changed anything with a record of B, so the refusals with A prove nothing.");
        }
    }

    /**
     * A hash of every table, so that any write shows.
     *
     * @return array<string, string>
     */
    private function snapshot(): array
    {
        $hashes = [];

        foreach (DB::select("select tablename from pg_tables where schemaname = 'public' order by tablename") as $row) {
            $table = $row->tablename;
            $hashes[$table] = (string) DB::selectOne("select md5(coalesce(string_agg(t::text, '|' order by t::text), '')) as hash from \"$table\" t")->hash;
        }

        return $hashes;
    }

    /**
     * @return list<class-string<resource>>
     */
    private function resources(): array
    {
        return array_values(Filament::getPanel('admin')->getResources());
    }

    /**
     * @param  class-string<resource>  $resource
     */
    private function takesRecord(string $resource, string $page): bool
    {
        $route = Route::getRoutes()->getByName($resource::getRouteBaseName(Filament::getPanel('admin')).'.'.$page);
        $this->assertNotNull($route, "$resource has no route for the page $page.");

        return str_contains($route->uri(), '{record}');
    }

    /**
     * @param  class-string<resource>  $resource
     * @return class-string|null
     */
    private function recordPage(string $resource): ?string
    {
        foreach ($resource::getPages() as $registration) {
            $page = $registration->getPage();
            if (is_subclass_of($page, EditRecord::class) || is_subclass_of($page, ViewRecord::class)) {
                return $page;
            }
        }

        return null;
    }

    /**
     * @param  class-string<resource>  $resource
     * @param  array<string, mixed>  $parameters
     */
    private function pageStatus(string $resource, string $page, array $parameters, Organization $tenant): int
    {
        return $this->actingAs($this->actor)->get($resource::getUrl($page, $parameters, tenant: $tenant))->status();
    }

    /**
     * @param  callable(): Testable  $mount
     * @return list<string>
     */
    private function pageHeaderActionNames(callable $mount): array
    {
        $livewire = $mount()->instance();

        return method_exists($livewire, 'getCachedHeaderActions') ? $this->flatNames($livewire->getCachedHeaderActions()) : [];
    }

    private function label(string $class): string
    {
        return str_replace('App\\Filament\\Resources\\', '', $class);
    }

    /**
     * Only a refusal is caught. Any other exception fails the crawl, because
     * a call that breaks before the action runs proves nothing.
     */
    private function attempt(callable $call): void
    {
        try {
            $call();
        } catch (AuthorizationException|HttpException|ModelNotFoundException|OrganizationMismatchException|ValidationException) {
            // A refusal. The caller checks the result.
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function livewire(string $component, array $parameters): Testable
    {
        $this->actingAs($this->actor);
        Filament::setTenant($this->organizationB);

        return Livewire::test($component, $parameters);
    }

    /**
     * @param  class-string<RelationManager>  $relationManager
     */
    private function relationshipName(string $relationManager): string
    {
        return (string) (new ReflectionProperty($relationManager, 'relationship'))->getValue();
    }

    /**
     * @param  array<Action|ActionGroup|mixed>  $actions
     * @return list<string>
     */
    private function flatNames(array $actions): array
    {
        $names = [];

        foreach ($actions as $action) {
            if ($action instanceof ActionGroup) {
                $names = [...$names, ...array_keys($action->getFlatActions())];
            } elseif ($action instanceof Action) {
                $names[] = (string) $action->getName();
            }
        }

        return $names;
    }
}
