<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrganizationRole;
use App\Models\Compartment;
use App\Models\Group;
use App\Models\Organization;
use App\Models\User;
use App\Services\CompartmentAccessService;
use App\Services\CompartmentService;
use App\Services\GroupAccessService;
use App\Services\OrganizationContext;
use App\Services\OrganizationMembershipService;
use App\Services\UserAdministrationService;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ViewRecord;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PhpMqtt\Client\Facades\MQTT;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Tests\Fakes\FakeMqttClient;
use Tests\Support\CreatesOrganizationRecords;
use Tests\Support\MakesManagers;
use Tests\TestCase;

/**
 * ADR-0022: admin is a strict superset of manager. An organization admin may
 * do everything that a manager of the same organization may do to other
 * people, groups and compartments, in both modes (#491).
 *
 * The own account is not part of this test: an organization admin does not
 * act on it in the panel (ADR-0067 decision 20).
 * OrganizationAuthorizationMatrixTest shows that rule.
 */
class OrganizationAdminCoversManagerTest extends TestCase
{
    use CreatesOrganizationRecords;
    use MakesManagers;
    use RefreshDatabase;

    private Organization $organization;

    private User $manager;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        Notification::fake();
        MQTT::shouldReceive('connection')->andReturn(new FakeMqttClient);

        $this->organization = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
        $this->manager = $this->makeManagerOf($this->organization);
        $this->admin = $this->memberIn($this->organization);
        app(OrganizationMembershipService::class)->changeRole($this->organization, $this->admin, OrganizationRole::Admin);
    }

    /**
     * @return iterable<string, array{0: bool}>
     */
    public static function modes(): iterable
    {
        yield 'multi-organization mode on' => [true];
        yield 'multi-organization mode off' => [false];
    }

    #[DataProvider('modes')]
    public function test_an_admin_may_do_every_service_action_of_a_manager(bool $multiOrganization): void
    {
        config()->set('organizations.multi_organization', $multiOrganization);

        $ofManager = $this->allowedServiceActions($this->manager);
        $ofAdmin = $this->allowedServiceActions($this->admin);

        // A broken call must not make the comparison pass by allowing nothing.
        $expected = array_keys($this->serviceActions($this->manager, $this->memberIn($this->organization)));
        // With the mode on, only a platform admin deletes accounts.
        foreach (array_diff($expected, $multiOrganization ? ['delete account'] : []) as $action) {
            $this->assertContains("$action: member", $ofManager);
        }
        $this->assertSame([], array_values(array_diff($ofManager, $ofAdmin)), 'Only a manager may do this.');
    }

    #[DataProvider('modes')]
    public function test_an_admin_sees_every_page_and_action_of_a_manager(bool $multiOrganization): void
    {
        config()->set('organizations.multi_organization', $multiOrganization);
        $records = $this->panelRecords();

        $ofManager = $this->offeredInPanel($this->manager, $records);
        $ofAdmin = $this->offeredInPanel($this->admin, $records);

        // Without these, the comparison would prove nothing.
        foreach ([
            'ListUsers #0::create',
            'EditUser #0::sendPasswordResetLink',
            'UserResource CompartmentAccessesRelationManager #0::row revokeAccess',
            'EditGroup #0',
            'GroupResource MembersRelationManager #0::addMember',
            'GroupResource CompartmentAccessesRelationManager #0::grantAccess',
            'ViewCompartment #0',
            'CompartmentResource UserAccessesRelationManager #0::grantAccess',
        ] as $expected) {
            $this->assertContains($expected, $ofManager, implode(', ', $ofManager));
        }
        $this->assertSame([], array_values(array_diff($ofManager, $ofAdmin)), 'The panel offers this only to a manager.');
    }

    /**
     * Each action runs in a transaction that is rolled back.
     *
     * @return list<string> "<action>: <target>"
     */
    private function allowedServiceActions(User $actor): array
    {
        $allowed = [];

        foreach (['member', 'manager'] as $kind) {
            $target = $kind === 'member' ? $this->memberIn($this->organization) : $this->makeManagerOf($this->organization);
            $target->forceFill(['email_verified_at' => null])->save();

            foreach ($this->serviceActions($actor, $target) as $name => $action) {
                $this->actingAs($actor->refresh());
                app(OrganizationContext::class)->set($this->organization);
                DB::beginTransaction();

                try {
                    if ($action() !== false) {
                        $allowed[] = "$name: $kind";
                    }
                } catch (AuthorizationException) {
                    // Refused.
                } finally {
                    DB::rollBack();
                }
            }
        }

        return $allowed;
    }

    /**
     * An action is refused when it throws an AuthorizationException or
     * returns false.
     *
     * @return array<string, Closure(): mixed>
     */
    private function serviceActions(User $actor, User $target): array
    {
        $administration = app(UserAdministrationService::class);
        $access = app(CompartmentAccessService::class);
        $groups = app(GroupAccessService::class);
        $setup = $this->recordsAdmin();

        /** @var Compartment $granted */
        $granted = $this->recordIn(Compartment::class, $this->organization);
        /** @var Compartment $free */
        $free = $this->recordIn(Compartment::class, $this->organization);
        /** @var Group $group */
        $group = $this->recordIn(Group::class, $this->organization);
        /** @var Group $emptyGroup */
        $emptyGroup = $this->recordIn(Group::class, $this->organization);
        $access->grantAccess($target, $granted, actor: $setup);
        $groups->addUser($group, $target, actor: $setup);
        $groups->grantCompartmentAccess($group, $granted, actor: $setup);

        return [
            'change account' => fn (): bool => $administration->canManageAccount($actor, $target),
            'change profile' => fn (): User => $administration->updateProfile($actor, $target, 'New', 'Name', $target->email),
            'delete account' => fn (): bool => $administration->deleteUser($actor, $target),
            'send password reset' => fn (): string => $administration->sendPasswordResetLink($actor, $target),
            'send verification email' => fn (): bool => $administration->sendVerificationEmail($actor, $target),
            'remove from organization' => fn () => $administration->removeMembers($actor, $this->organization, [$target]),
            'grant access' => fn () => $access->grantAccess($target, $free, actor: $actor),
            'revoke access' => fn () => $access->revokeAccess($target, $granted, $actor),
            'create group' => fn (): Group => $groups->createGroup('New', actor: $actor, organization: $this->organization),
            'add to group' => fn () => $groups->addUser($emptyGroup, $target, actor: $actor),
            'remove from group' => fn () => $groups->removeUser($group, $target, $actor),
            'grant group access' => fn () => $groups->grantCompartmentAccess($group, $free, actor: $actor),
            'revoke group access' => fn () => $groups->revokeCompartmentAccess($group, $granted, $actor),
            'archive group' => fn () => $groups->archiveGroup($group, $actor),
            'open compartment' => fn (): bool => $access->requestOpen($actor, $free, requireAcceptedTerms: false)['authorized'],
            'change content note' => fn (): Compartment => app(CompartmentService::class)->updateContentNote($actor, $free, 'Note'),
            'request help' => fn (): string => app(CompartmentService::class)->requestHelp($actor, $free, 'Help', null),
        ];
    }

    /**
     * Per resource of a manager, the records that both actors look at.
     *
     * @return array<class-string, list<array{record: Model, related: array<class-string, Model>}>>
     */
    private function panelRecords(): array
    {
        $records = [];
        $this->actingAs($this->manager->refresh());
        Filament::setTenant($this->organization);

        foreach (Filament::getPanel('admin')->getResources() as $resource) {
            if (! $resource::canAccess()) {
                continue;
            }

            $owners = [$this->recordIn($resource::getModel(), $this->organization)];
            if ($resource::getModel() === User::class) {
                $owners[] = $this->makeManagerOf($this->organization);
            }

            foreach ($owners as $owner) {
                $related = [];
                foreach ($resource::getRelations() as $manager) {
                    $model = $owner->{(new ReflectionProperty($manager, 'relationship'))->getValue()}()->getRelated()::class;
                    $related[$manager] = $this->relatedRecordIn($model, $this->organization, $owner);
                }
                $records[$resource][] = ['record' => $owner, 'related' => $related];
            }
        }

        return $records;
    }

    /**
     * Every page that opens, and every action that is visible there.
     *
     * @param  array<class-string, list<array{record: Model, related: array<class-string, Model>}>>  $records
     * @return list<string>
     */
    private function offeredInPanel(User $actor, array $records): array
    {
        $offered = [];
        $this->actingAs($actor->refresh());
        Filament::setTenant($this->organization);

        foreach ($records as $resource => $entries) {
            foreach ($entries as $index => ['record' => $record, 'related' => $related]) {
                $recordPage = null;

                foreach ($resource::getPages() as $name => $registration) {
                    $page = $registration->getPage();
                    $takesRecord = is_subclass_of($page, EditRecord::class) || is_subclass_of($page, ViewRecord::class);
                    $parameters = $takesRecord ? ['record' => $record->getKey()] : [];

                    if ($this->get($resource::getUrl($name, $parameters))->status() !== 200) {
                        continue;
                    }

                    $label = class_basename($page)." #$index";
                    $offered[] = $label;
                    $recordPage = $takesRecord ? $page : $recordPage;
                    $livewire = Livewire::test($page, $parameters)->instance();

                    foreach ($this->visible($livewire->getCachedHeaderActions()) as $action) {
                        $offered[] = "$label::$action";
                    }
                    if ($livewire instanceof ListRecords) {
                        array_push($offered, ...$this->visibleInTable($livewire, $record, $label));
                    }
                }

                foreach ($related as $manager => $relatedRecord) {
                    if ($recordPage === null || ! $manager::canViewForRecord($record, $recordPage)) {
                        continue;
                    }

                    $label = class_basename($resource).' '.class_basename($manager)." #$index";
                    $offered[] = $label;
                    $livewire = Livewire::test($manager, ['ownerRecord' => $record, 'pageClass' => $recordPage])->instance();
                    array_push($offered, ...$this->visibleInTable($livewire, $relatedRecord, $label));
                }
            }
        }

        return $offered;
    }

    /**
     * @return list<string>
     */
    private function visibleInTable(HasTable $livewire, Model $record, string $label): array
    {
        $table = $livewire->getTable();
        $rowRecord = $livewire->getTableRecord((string) $record->getKey());
        $this->assertNotNull($rowRecord, "$label does not list the record.");

        $names = [
            ...$this->visible($table->getHeaderActions()),
            ...array_map(static fn (string $name): string => "row $name", $this->visible($table->getRecordActions(), $rowRecord)),
            ...array_map(static fn (string $name): string => "bulk $name", $this->visible($table->getFlatBulkActions())),
        ];

        return array_map(static fn (string $name): string => "$label::$name", $names);
    }

    /**
     * @param  array<Action|ActionGroup>  $actions
     * @return list<string>
     */
    private function visible(array $actions, ?Model $record = null): array
    {
        $names = [];

        foreach ($actions as $action) {
            if ($action instanceof ActionGroup) {
                array_push($names, ...$this->visible($action->getActions(), $record));

                continue;
            }

            $action = $record === null ? $action : (clone $action)->record($record);
            if ($action->isVisible()) {
                $names[] = (string) $action->getName();
            }
        }

        return $names;
    }
}
