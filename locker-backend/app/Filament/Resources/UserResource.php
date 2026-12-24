<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\Permission;
use App\Enums\Role;
use App\Filament\Resources\UserResource\Pages;
use App\Filament\Resources\UserResource\RelationManagers\CompartmentAccessesRelationManager;
use App\Filament\Resources\UserResource\RelationManagers\GroupMembershipsRelationManager;
use App\Filament\Support\TenantScope;
use App\Models\Organization;
use App\Models\TermsDocument;
use App\Models\User;
use App\Services\UserAdministrationService;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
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
        return $record instanceof User && self::canManageAccount($record);
    }

    public static function canDelete(Model $record): bool
    {
        return $record instanceof User && self::canManageAccount($record);
    }

    public static function canDeleteAny(): bool
    {
        return self::actor()?->can(Permission::UsersManage->value) ?? false;
    }

    /**
     * ADR-0067 decision 17: only the members of the tenant. A user who is not
     * a member is not found, so their URLs return 404. A user can be a member
     * of several organizations; the relation managers show only the data of
     * the tenant.
     *
     * @return Builder<User>
     */
    public static function getEloquentQuery(): Builder
    {
        return User::query()
            ->whereHas('organizations', fn (Builder $organizations): Builder => $organizations->whereKey(TenantScope::organizationId()));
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

        return $labels === [] ? [Role::User->label()] : $labels;
    }

    public static function table(Table $table): Table
    {
        $currentTermsVersion = TermsDocument::currentActiveVersionNumber();

        return $table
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
                    DeleteBulkAction::make()
                        // Both guards below need the actual records. Without this
                        // the "select all" path hands Filament a bare query and
                        // deletes through it, skipping model events entirely.
                        ->fetchSelectedRecords()
                        ->modalDescription(fn (Collection $records): string => self::deleteConfirmation($records))
                        ->before(function (DeleteBulkAction $action, Collection $records) {
                            if ($records->contains(fn (Model $record): bool => $record instanceof User && ! self::canManageAccount($record))) {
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
                ]),
            ]);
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
            'index' => Pages\ListUsers::route('/'),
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
     * Whether the signed-in user may change the account itself: the profile,
     * the password, the verification and the deletion.
     */
    public static function canManageAccount(User $record): bool
    {
        $actor = self::actor();

        return $actor instanceof User
            && app(UserAdministrationService::class)->canManageAccount($actor, $record);
    }

    /**
     * The confirmation text of a user deletion. It names each organization
     * that loses its last admin (ADR-0067 decision 13). It names them only
     * when the actor may delete every selected user, so the text never shows
     * an organization outside the rights of the actor (decision 17).
     *
     * @param  iterable<int, Model>  $records
     */
    public static function deleteConfirmation(iterable $records): string
    {
        $users = collect($records)->filter(fn (Model $record): bool => $record instanceof User);
        $mayDeleteAll = $users->every(fn (User $user): bool => self::canManageAccount($user));
        $organizations = $mayDeleteAll ? app(UserAdministrationService::class)->organizationsLeftWithoutAdmin($users) : [];

        if ($organizations === []) {
            return __('filament-actions::modal.confirmation');
        }

        return trans_choice(
            '{1} :organizations will have no organization admin after this.|[2,*] :organizations will have no organization admin after this.',
            count($organizations),
            ['organizations' => implode(', ', $organizations)],
        );
    }

    private static function actor(): ?User
    {
        $actor = Auth::user();

        return $actor instanceof User ? $actor : null;
    }
}
