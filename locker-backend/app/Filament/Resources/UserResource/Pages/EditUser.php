<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\Pages;

use App\Enums\OrganizationRole;
use App\Enums\Permission;
use App\Enums\Role;
use App\Filament\Resources\UserResource;
use App\Models\User;
use App\Services\UserAdministrationService;
use Filament\Actions;
use Filament\Forms\Components\Radio;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function authorizeAccess(): void
    {
        abort_unless(UserResource::canView($this->getRecord()), 403);
    }

    protected function getFormActions(): array
    {
        if (! UserResource::canEdit($this->getRecord())) {
            return [
                $this->getCancelFormAction(),
            ];
        }

        return parent::getFormActions();
    }

    protected function beforeSave(): void
    {
        abort_unless(UserResource::canEdit($this->getRecord()), 403);
    }

    /**
     * Save through the profile rule of the app: a changed email loses its
     * verification and gets a verification email. Otherwise an admin could
     * give a verified account an address the admin does not own.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless($record instanceof User, 404);

        return app(UserAdministrationService::class)->updateProfile(
            self::currentUser(),
            $record,
            (string) $data['first_name'],
            (string) $data['last_name'],
            (string) $data['email'],
        );
    }

    /**
     * An account without an organization can hold no grant and no group.
     */
    public function getRelationManagers(): array
    {
        $record = $this->getRecord();

        return $record instanceof User && self::isMember($record) ? parent::getRelationManagers() : [];
    }

    private static function isMember(User $record): bool
    {
        return in_array(UserResource::tenant()->id, $record->organizationIds(), true);
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\ActionGroup::make([
                Actions\Action::make('sendPasswordResetLink')
                    ->label(__('Send password reset email'))
                    ->icon('heroicon-o-key')
                    ->color('warning')
                    ->visible(fn (User $record): bool => UserResource::canManageAccount($record))
                    ->requiresConfirmation()
                    ->modalHeading(__('Send password reset email'))
                    ->modalDescription(__('Should a password reset email be sent to this user?'))
                    ->modalSubmitActionLabel(__('Yes, send password reset email'))
                    ->action(function (User $record): void {
                        $status = app(UserAdministrationService::class)->sendPasswordResetLink(
                            actor: self::currentUser(),
                            target: $record,
                        );

                        if ($status === Password::RESET_LINK_SENT) {
                            Notification::make()
                                ->title(__('Password reset email sent'))
                                ->success()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title(__('Password reset email could not be sent'))
                            ->body(trans($status))
                            ->danger()
                            ->send();
                    }),
                Actions\Action::make('sendVerificationEmail')
                    ->label(__('Send verification email'))
                    ->icon('heroicon-o-envelope')
                    ->color('info')
                    ->visible(fn (User $record): bool => UserResource::canManageAccount($record))
                    ->hidden(fn (User $record): bool => $record->hasVerifiedEmail())
                    ->requiresConfirmation()
                    ->modalHeading(__('Send verification email'))
                    ->modalDescription(__('Should a verification email be sent to this user?'))
                    ->modalSubmitActionLabel(__('Yes, send verification email'))
                    ->action(function (User $record): void {
                        if (! app(UserAdministrationService::class)->sendVerificationEmail(self::currentUser(), $record)) {
                            Notification::make()
                                ->title(__('Email address is already verified'))
                                ->warning()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title(__('Verification email sent'))
                            ->success()
                            ->send();
                    }),
                Actions\Action::make('changeRole')
                    ->visible(fn (): bool => self::currentUserCanManageRoles())
                    ->label(__('Change role'))
                    ->icon('heroicon-o-identification')
                    ->modalHeading(__('Change user role'))
                    ->fillForm(fn (User $record): array => [
                        'role' => self::currentRole($record),
                    ])
                    ->form([
                        Radio::make('role')
                            ->label(__('Role'))
                            ->required()
                            ->live()
                            ->options(fn (User $record): array => self::roleOptions($record))
                            ->helperText(fn (User $record): ?string => self::currentRole($record) === null
                                ? (string) __('This person is an organization admin. The roles User and Manager take that role away.')
                                : null),
                        TextEntry::make('alertWarning')
                            ->hiddenLabel()
                            ->color('danger')
                            ->state(fn (User $record, Get $get): ?string => self::roleChangeWarning($record, $get('role')))
                            ->visible(fn (User $record, Get $get): bool => self::roleChangeWarning($record, $get('role')) !== null),
                    ])
                    ->action(function (User $record, array $data): void {
                        [$role, $roleInDefault] = self::rolesOf($data['role']);

                        $changed = app(UserAdministrationService::class)->changeRole(self::currentUser(), $record, $role, $roleInDefault);

                        if (! $changed) {
                            Notification::make()
                                ->title(__('Cannot change role'))
                                ->body(__('The last platform administrator cannot lose this role.'))
                                ->danger()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title(__('Role updated'))
                            ->body(config('organizations.multi_organization') ? (string) __('The roles in the organizations stay the same.') : null)
                            ->success()
                            ->send();
                    }),
                self::organizationRoleAction('makeManager', OrganizationRole::Manager)
                    ->label(__('Make manager'))
                    ->icon('heroicon-o-user-plus')
                    ->visible(fn (User $record): bool => UserResource::canManageOrganizationRoles() && self::isMember($record)
                        && ! $record->isManagerOfOrganization(UserResource::tenant()->id)
                        && ! $record->isAdminOfOrganization(UserResource::tenant()->id))
                    ->modalDescription(fn (User $record): string => __(':name can then manage the users and groups of :organization and open its compartments.', ['name' => $record->fullName(), 'organization' => UserResource::tenant()->name])),
                self::organizationRoleAction('removeManager', OrganizationRole::Member)
                    ->label(__('Remove manager role'))
                    ->icon('heroicon-o-user-minus')
                    ->color('danger')
                    ->visible(fn (User $record): bool => UserResource::canManageOrganizationRoles() && $record->isManagerOfOrganization(UserResource::tenant()->id))
                    ->modalDescription(fn (User $record): Htmlable => UserResource::managerLossConfirmation(
                        __(':name stays a member of :organization.', ['name' => $record->fullName(), 'organization' => UserResource::tenant()->name]),
                        $record,
                    )),
                self::organizationRoleAction('makeOrganizationAdmin', OrganizationRole::Admin)
                    ->label(__('Make organization admin'))
                    ->icon('heroicon-o-shield-check')
                    ->visible(fn (User $record): bool => UserResource::canManageOrganizationRoles() && self::isMember($record) && ! $record->isAdminOfOrganization(UserResource::tenant()->id))
                    ->modalDescription(fn (User $record): string => __(':name can then manage the users, groups and lockers of :organization.', ['name' => $record->fullName(), 'organization' => UserResource::tenant()->name])),
                self::organizationRoleAction('removeOrganizationAdmin', OrganizationRole::Member)
                    ->label(__('Remove organization admin role'))
                    ->icon('heroicon-o-shield-exclamation')
                    ->color('danger')
                    ->visible(fn (User $record): bool => UserResource::canManageOrganizationRoles() && $record->isAdminOfOrganization(UserResource::tenant()->id))
                    ->modalDescription(fn (User $record): Htmlable => UserResource::confirmation(
                        __(':name stays a member of :organization.', ['name' => $record->fullName(), 'organization' => UserResource::tenant()->name]),
                        [$record],
                        UserResource::tenant(),
                        staysMember: true,
                    )),
            ])
                ->label(__('Actions'))
                ->icon('heroicon-o-ellipsis-horizontal')
                ->dropdownWidth(Width::ExtraSmall)
                ->button(),
            Actions\Action::make('removeFromOrganization')
                ->label(__('Remove from organization'))
                ->color('danger')
                ->outlined()
                ->visible(fn (User $record): bool => UserResource::canRemoveMember($record))
                ->requiresConfirmation()
                ->modalDescription(fn (User $record): Htmlable => UserResource::confirmation(
                    __(':name loses all compartment access and group memberships in :organization. The account and other organizations stay the same.', ['name' => $record->fullName(), 'organization' => UserResource::tenant()->name]),
                    [$record],
                    UserResource::tenant(),
                ))
                ->successNotificationTitle(__('Removed from organization'))
                // The person is not in this organization any more, so the page is gone.
                ->successRedirectUrl(fn (): string => UserResource::getUrl('index'))
                ->action(function (Actions\Action $action, User $record): void {
                    app(UserAdministrationService::class)->removeMembers(self::currentUser(), UserResource::tenant(), [$record]);

                    $action->success();
                }),
            Actions\DeleteAction::make()
                ->visible(fn (User $record): bool => UserResource::canDeleteAccount($record))
                ->modalDescription(fn (User $record): Htmlable => UserResource::confirmation(
                    config('organizations.multi_organization')
                        ? __('This deletes the account of :name in all organizations. This cannot be undone.', ['name' => $record->fullName()])
                        : __('filament-actions::modal.confirmation'),
                    [$record],
                ))
                ->before(function (Actions\DeleteAction $action, User $record) {
                    if ($record->isPlatformAdmin() && ! User::hasOtherAdmin($record->id)) {
                        Notification::make()
                            ->title(__('Cannot delete user'))
                            ->body(__('The last platform administrator cannot be deleted.'))
                            ->danger()
                            ->send();
                        $action->cancel();
                    }
                })
                // The check above is only fast feedback; the service re-checks
                // under a lock so a concurrent demotion cannot slip through.
                ->using(function (User $record): bool {
                    $deleted = app(UserAdministrationService::class)->deleteUser(self::currentUser(), $record);

                    if (! $deleted) {
                        Notification::make()
                            ->title(__('Cannot delete user'))
                            ->body(__('The last platform administrator cannot be deleted.'))
                            ->danger()
                            ->send();
                    }

                    return $deleted;
                }),
        ];
    }

    private static function organizationRoleAction(string $name, OrganizationRole $role): Actions\Action
    {
        return Actions\Action::make($name)
            ->requiresConfirmation()
            ->action(function (User $record) use ($role): void {
                app(UserAdministrationService::class)->changeOrganizationRole(self::currentUser(), $record, UserResource::tenant(), $role);

                Notification::make()->title(__('Role updated'))->success()->send();
            });
    }

    /**
     * The user's effective single role for the picker. With one organization,
     * the picker also offers the manager role of that organization. It has no
     * option for an organization admin. For such a user, no role is selected,
     * so an unchanged save does not take the admin role away.
     */
    private static function currentRole(User $record): ?string
    {
        $isSingleOrganization = ! config('organizations.multi_organization');

        return match (true) {
            $record->isPlatformAdmin() => Role::PlatformAdmin->value,
            $isSingleOrganization && $record->isManagerOfOrganization(UserResource::tenant()->id) => OrganizationRole::Manager->value,
            $isSingleOrganization && $record->isAdminOfOrganization(UserResource::tenant()->id) => null,
            default => Role::User->value,
        };
    }

    /**
     * The platform role and the role in the default organization that an
     * option of the picker stands for.
     *
     * @return array{Role, OrganizationRole}
     */
    private static function rolesOf(string $option): array
    {
        return $option === OrganizationRole::Manager->value
            ? [Role::User, OrganizationRole::Manager]
            : [Role::from($option), OrganizationRole::Member];
    }

    /**
     * The dialog renders this before it validates the option.
     */
    private static function roleChangeWarning(User $record, ?string $option): ?string
    {
        return $option === null || ! array_key_exists($option, self::roleOptions($record))
            ? null
            : UserResource::alertWarning(app(UserAdministrationService::class)->organizationsLeftWithoutAlertRecipientByRole($record, ...self::rolesOf($option)));
    }

    /**
     * The manager role is a role in the organization, so only a member can get it.
     *
     * @return array<string, string>
     */
    private static function roleOptions(User $record): array
    {
        $offersManager = ! config('organizations.multi_organization') && self::isMember($record);

        return [
            Role::User->value => Role::User->label(),
            ...($offersManager ? [OrganizationRole::Manager->value => (string) __('Manager')] : []),
            Role::PlatformAdmin->value => Role::PlatformAdmin->label(),
        ];
    }

    private static function currentUserCanManageRoles(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->can(Permission::RolesManage->value);
    }

    private static function currentUser(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
}
