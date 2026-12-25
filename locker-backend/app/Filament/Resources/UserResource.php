<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\Permission;
use App\Enums\Role;
use App\Filament\Resources\UserResource\Pages;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Filament\Resources\UserResource\RelationManagers\CompartmentAccessesRelationManager;
use App\Filament\Resources\UserResource\RelationManagers\GroupMembershipsRelationManager;
use App\Filament\Support\TenantScope;
use App\Models\Organization;
use App\Models\TermsDocument;
use App\Models\User;
use App\Services\OrganizationContext;
use App\Services\UserAdministrationService;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static ?int $navigationSort = 10;

    public static function getNavigationGroup(): ?string
    {
        return __('Access management');
    }

    public static function getNavigationLabel(): string
    {
        return __('Users');
    }

    public static function getModelLabel(): string
    {
        return __('User');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Users');
    }

    public static function canAccess(): bool
    {
        return self::actor()?->can(Permission::UsersManage->value) ?? false;
    }

    public static function canCreate(): bool
    {
        return self::actor()?->can(Permission::UsersManage->value) ?? false;
    }

    public static function canView(Model $record): bool
    {
        return $record instanceof User && (self::actor()?->can(Permission::UsersManage->value) ?? false);
    }

    public static function canEdit(Model $record): bool
    {
        $actor = self::actor();

        return $actor instanceof User
            && $record instanceof User
            && app(UserAdministrationService::class)->canChangeProfile($actor, $record);
    }

    public static function canDelete(Model $record): bool
    {
        return $record instanceof User && self::canDeleteAccount($record);
    }

    /**
     * Who deletes accounts at all (UserAdministrationService::canDeleteAccounts()).
     */
    public static function canDeleteAny(): bool
    {
        $actor = self::actor();

        return $actor instanceof User && app(UserAdministrationService::class)->canDeleteAccounts($actor);
    }

    /**
     * ADR-0067 decision 17: only the members of the tenant. A user who is not
     * a member is not found, so their URLs return 404. A user can be a member
     * of several organizations; the relation managers show only the data of
     * the tenant.
     *
     * A platform admin also finds the accounts without any organization, in
     * each tenant. Nobody else could find and delete them (decision 20).
     *
     * @return Builder<User>
     */
    public static function getEloquentQuery(): Builder
    {
        return User::query()->where(function (Builder $query): void {
            self::onlyMembers($query);

            if (self::seesAccountsWithoutOrganization()) {
                $query->orWhereDoesntHave('organizations');
            }
        });
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public static function onlyMembers(Builder $query): Builder
    {
        return $query->whereHas('organizations', fn (Builder $organizations): Builder => $organizations->whereKey(TenantScope::organizationId()));
    }

    public static function seesAccountsWithoutOrganization(): bool
    {
        return self::actor()?->can(Permission::RolesManage->value) ?? false;
    }

    public static function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('first_name')
                    ->label(__('First name'))
                    ->required()
                    ->disabled(fn (?User $record): bool => $record instanceof User && ! self::canEdit($record)),
                Forms\Components\TextInput::make('last_name')
                    ->label(__('Last name'))
                    ->required()
                    ->disabled(fn (?User $record): bool => $record instanceof User && ! self::canEdit($record)),
                Forms\Components\TextInput::make('email')
                    ->label(__('Email'))
                    ->email()
                    ->required()
                    // Emails are stored lowercase, so the unique check must compare lowercase too (#371).
                    // Only on edit: creating a user with an existing email reuses that account.
                    ->mutateStateForValidationUsing(fn (?string $state): ?string => $state === null ? null : Str::lower($state))
                    ->rule(
                        fn (?User $record) => Rule::unique('users', 'email')->ignore($record?->id),
                        fn (?User $record): bool => $record instanceof User,
                    )
                    ->disabled(fn (?User $record): bool => $record instanceof User && ! self::canEdit($record)),
                TextEntry::make('roles')
                    ->label(__('Roles'))
                    ->badge()
                    ->state(fn (?User $record): array => $record instanceof User ? self::roleLabels($record) : [])
                    ->visible(fn (?User $record): bool => $record instanceof User),
            ]);
    }

    /**
     * Localized labels for the user's assigned roles; users without any
     * stored role binding are plain users. The organization role shows only
     * for the current tenant (ADR-0067 decision 17).
     *
     * @return list<string>
     */
    public static function roleLabels(User $user): array
    {
        $labels = [];

        foreach ($user->roleNames() as $roleName) {
            $role = Role::tryFrom($roleName);

            if ($role !== null) {
                $labels[] = $role->label();
            }
        }

        $tenant = Filament::getTenant();

        // With one organization, the platform admin badge already says it.
        $isImplied = $user->isPlatformAdmin() && ! config('organizations.multi_organization');

        if (! $isImplied && $tenant instanceof Organization && $user->isAdminOfOrganization((int) $tenant->getKey())) {
            $labels[] = __('Organization admin');
        }

        if ($tenant instanceof Organization && $user->isManagerOfOrganization((int) $tenant->getKey())) {
            $labels[] = __('Manager');
        }

        return $labels === [] ? [Role::User->label()] : $labels;
    }

    public static function table(Table $table): Table
    {
        $currentTermsVersion = TermsDocument::currentActiveVersionNumber();

        return $table
            ->description(fn (ListUsers $livewire): ?string => $livewire->activeTab === ListUsers::WITHOUT_ORGANIZATION
                ? (string) __('These accounts belong to no organization and have no access. To add a person again, create a user with the same email.')
                : null)
            // The row actions check the roles and the organizations of each user.
            ->modifyQueryUsing(fn ($query) => $query->with(['userRoles', 'organizations', 'latestTermsAcceptance.acceptedVersion']))
            ->columns([
                Tables\Columns\TextColumn::make('first_name')
                    ->label(__('First name'))
                    ->searchable(),
                Tables\Columns\TextColumn::make('last_name')
                    ->label(__('Last name'))
                    ->searchable(),
                Tables\Columns\TextColumn::make('email')
                    ->label(__('Email'))
                    ->searchable(),
                Tables\Columns\TextColumn::make('email_verified_at')
                    ->label(__('Email verified at'))
                    ->dateTime()
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->label(__('Created at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updated_at')
                    ->label(__('Updated at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('roles')
                    ->label(__('Roles'))
                    ->badge()
                    ->state(fn (User $record): array => self::roleLabels($record)),
                Tables\Columns\IconColumn::make('terms_current_accepted')
                    ->label(__('Current terms accepted'))
                    ->boolean()
                    ->state(function (User $record) use ($currentTermsVersion): bool {
                        if ($currentTermsVersion === null) {
                            return true;
                        }

                        $acceptedVersion = $record->latestTermsAcceptance?->acceptedVersion?->version;

                        return $acceptedVersion !== null
                            && $acceptedVersion === $currentTermsVersion;
                    }),
                Tables\Columns\TextColumn::make('latest_terms_version')
                    ->label(__('Last accepted terms version'))
                    ->state(fn (User $record): ?int => $record->latestTermsAcceptance?->acceptedVersion?->version)
                    ->placeholder('-'),
            ])
            ->filters([
                //
            ])
            ->actions([
                EditAction::make()
                    ->authorize(fn (User $record): bool => self::canView($record))
                    ->label(fn (User $record): string => self::canEdit($record) ? __('Edit') : __('View')),
            ])->actionsAlignment('left')
            ->bulkActions([
                BulkActionGroup::make([
                    self::removeMembersAction(),
                    DeleteBulkAction::make()
                        // Both guards below need the actual records. Without this
                        // the "select all" path hands Filament a bare query and
                        // deletes through it, skipping model events entirely.
                        ->fetchSelectedRecords()
                        ->visible(fn (): bool => self::canDeleteAny())
                        ->modalDescription(fn (Collection $records): Htmlable => self::confirmation(
                            config('organizations.multi_organization')
                                ? __('This deletes the selected accounts in all organizations. This cannot be undone.')
                                : __('filament-actions::modal.confirmation'),
                            $records,
                        ))
                        ->before(function (DeleteBulkAction $action, Collection $records) {
                            if ($records->contains(fn (Model $record): bool => $record instanceof User && ! self::canDeleteAccount($record))) {
                                Notification::make()
                                    ->title(__('Cannot delete user'))
                                    ->body(__('This user cannot be deleted.'))
                                    ->danger()
                                    ->send();
                                $action->cancel();

                                return;
                            }

                            $adminCount = User::adminRoleCount();
                            $deletedAdmins = $records->filter(fn (Model $record): bool => $record instanceof User && $record->isPlatformAdmin())->count();

                            if ($adminCount - $deletedAdmins < 1) {
                                Notification::make()
                                    ->title(__('Cannot delete user'))
                                    ->body(__('The last platform administrator cannot be deleted.'))
                                    ->danger()
                                    ->send();
                                $action->cancel();
                            }
                        })
                        // Deleting the selection one record at a time can strand
                        // the installation without an admin when another request
                        // demotes one in between, so the service commits the whole
                        // selection under a lock or none of it.
                        ->using(function (DeleteBulkAction $action, Collection $records): void {
                            $actor = self::actor();
                            abort_unless($actor instanceof User, 403);

                            $deleted = app(UserAdministrationService::class)->deleteUsers(
                                actor: $actor,
                                targets: $records->filter(fn (Model $record): bool => $record instanceof User),
                            );

                            if ($deleted) {
                                return;
                            }

                            $action->reportCompleteBulkProcessingFailure();

                            Notification::make()
                                ->title(__('Cannot delete user'))
                                ->body(__('The last platform administrator cannot be deleted.'))
                                ->danger()
                                ->send();
                        }),
                ])->dropdownWidth(Width::ExtraSmall),
            ]);
    }

    /**
     * Removes the selected members, all of them or none.
     */
    private static function removeMembersAction(): BulkAction
    {
        return BulkAction::make('removeFromOrganization')
            ->label(__('Remove from organization'))
            ->icon('heroicon-m-user-minus')
            ->color('danger')
            ->visible(fn (ListUsers $livewire): bool => self::removesMembers() && $livewire->activeTab !== ListUsers::WITHOUT_ORGANIZATION)
            ->requiresConfirmation()
            ->modalDescription(fn (Collection $records): Htmlable => self::confirmation(trans_choice(
                '{1} :count person loses all compartment access and group memberships in :organization. The account and other organizations stay the same.|[2,*] :count people lose all compartment access and group memberships in :organization. The accounts and other organizations stay the same.',
                $records->count(),
                ['organization' => self::tenant()->name],
            ), $records, self::tenant()))
            ->action(function (Collection $records): void {
                $actor = self::actor();
                abort_unless($actor instanceof User, 403);
                $members = $records->filter(fn (Model $record): bool => $record instanceof User);

                try {
                    app(UserAdministrationService::class)->removeMembers($actor, self::tenant(), $members);
                } catch (AuthorizationException) {
                    Notification::make()
                        ->title(__('Cannot remove from organization'))
                        ->body(__('You may not remove at least one of the selected people. Nobody was removed.'))
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()->title(__('Removed from organization'))->success()->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    public static function getRelations(): array
    {
        return [
            CompartmentAccessesRelationManager::class,
            GroupMembershipsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }

    public static function canManageRecord(User $record): bool
    {
        $actor = self::actor();

        if (! $actor instanceof User) {
            return false;
        }

        return app(UserAdministrationService::class)->canManageUser($actor, $record);
    }

    /**
     * Whether the signed-in user may send the password reset and the
     * verification email. canEdit() is the rule for the name and the email.
     */
    public static function canManageAccount(User $record): bool
    {
        $actor = self::actor();

        return $actor instanceof User
            && app(UserAdministrationService::class)->canManageAccount($actor, $record);
    }

    public static function canDeleteAccount(User $record): bool
    {
        $actor = self::actor();

        return $actor instanceof User
            && app(UserAdministrationService::class)->canDeleteAccount($actor, $record);
    }

    /**
     * Whether the panel offers to give and take the roles of the tenant.
     * With one organization, "Change role" does it.
     */
    public static function canManageOrganizationRoles(): bool
    {
        $actor = self::actor();

        return $actor instanceof User
            && config('organizations.multi_organization')
            && app(UserAdministrationService::class)->canManageOrganizationRoles($actor, self::tenant());
    }

    public static function canRemoveMember(User $record): bool
    {
        $actor = self::actor();

        return $actor instanceof User
            && config('organizations.multi_organization')
            && in_array(self::tenant()->id, $record->organizationIds(), true)
            && app(UserAdministrationService::class)->canRemoveMember($actor, $record, self::tenant());
    }

    /**
     * Whether the actor removes members at all: a platform admin, or an admin
     * or manager of the tenant.
     */
    private static function removesMembers(): bool
    {
        $actor = self::actor();

        return $actor instanceof User
            && config('organizations.multi_organization')
            && ($actor->hasPermissionIn(self::tenant()->id, Permission::UsersManage) || self::canManageOrganizationRoles());
    }

    public static function tenant(): Organization
    {
        return app(OrganizationContext::class)->require();
    }

    /**
     * The confirmation text of a deletion, a removal or the loss of the
     * organization admin role. When an organization loses its last admin, a
     * warning names it and says what stops (ADR-0067 decisions 12 and 13). A
     * deletion and a removal also warn when nobody gets the alerts any more.
     *
     * @param  iterable<int, Model>  $records
     * @param  Organization|null  $only  The organization that changes; null for
     *                                   a deletion, which reaches all of them.
     * @param  bool  $staysMember  The users lose only the organization admin role.
     */
    public static function confirmation(string $text, iterable $records, ?Organization $only = null, bool $staysMember = false): Htmlable
    {
        $users = collect($records)->filter(fn (Model $record): bool => $record instanceof User);
        // A deletion can name other organizations. Name them only when the
        // actor may delete every user, so the text never shows an organization
        // outside the rights of the actor (decision 17).
        $mayName = $only !== null || $users->every(fn (User $user): bool => self::canDeleteAccount($user));
        $administration = app(UserAdministrationService::class);
        $organizations = $mayName ? $administration->organizationsLeftWithoutAdmin($users, $only) : [];
        $withoutAlerts = $mayName && ! $staysMember ? $administration->organizationsLeftWithoutAlertRecipient($users, $only) : [];

        $adminWarning = $organizations === [] ? null : trans_choice(
            '{1} :organizations will have no organization admin after this. Help requests and locker alerts then go only to the managers of this organization and to platform administrators who are members of it. Without such a person, nobody gets them.|[2,*] :organizations will have no organization admin after this. Help requests and locker alerts then go only to the managers of these organizations and to platform administrators who are members of them. Without such a person, nobody gets them.',
            count($organizations),
            ['organizations' => implode(', ', $organizations)],
        );

        return self::textWithWarnings($text, $adminWarning, self::alertWarning($withoutAlerts));
    }

    /**
     * The confirmation text of the loss of the manager role, with a warning
     * when the organization then has nobody who gets its alerts.
     */
    public static function managerLossConfirmation(string $text, User $record): Htmlable
    {
        $isLast = app(UserAdministrationService::class)->isLastAlertRecipient($record, self::tenant());

        return self::textWithWarnings($text, self::alertWarning($isLast ? [self::tenant()->name] : []));
    }

    /**
     * @param  list<string>  $organizations  The names of the organizations with nobody left who gets the alerts.
     */
    public static function alertWarning(array $organizations): ?string
    {
        return $organizations === []
            ? null
            : (string) __('After this, nobody gets the help requests and locker alerts of :organization.', ['organization' => implode(', ', $organizations)]);
    }

    private static function textWithWarnings(string $text, ?string ...$warnings): Htmlable
    {
        $html = e($text);

        foreach (array_filter($warnings) as $warning) {
            $html .= '<br><br><strong>'.e($warning).'</strong>';
        }

        return new HtmlString($html);
    }

    private static function actor(): ?User
    {
        $actor = Auth::user();

        return $actor instanceof User ? $actor : null;
    }
}
