<?php

declare(strict_types=1);

namespace App\Filament\Resources\GroupResource\RelationManagers;

use App\Enums\Permission;
use App\Filament\Support\AccessPickerOptions;
use App\Filament\Support\TenantScope;
use App\Models\Group;
use App\Models\User;
use App\Services\GroupAccessService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class MembersRelationManager extends RelationManager
{
    protected static string $relationship = 'activeMembers';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Members');
    }

    public function form(Schema $form): Schema
    {
        return $form->schema([]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->emptyStateHeading(__('No members'))
            ->recordTitleAttribute('email')
            // The Remove action reads the roles and organizations of each member.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['userRoles', 'organizations']))
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label(__('Name'))
                    ->state(fn (User $record): string => $record->fullName())
                    ->searchable(['first_name', 'last_name']),
                Tables\Columns\TextColumn::make('email')
                    ->label(__('Email'))
                    ->searchable(),
                // No "Removed at" column: the table only lists members who are
                // neither revoked nor expired, so it would always be empty.
                Tables\Columns\TextColumn::make('pivot.expires_at')
                    ->label(__('Expires at'))
                    ->dateTime()
                    ->placeholder(__('Never')),
            ])
            ->headerActions([
                Action::make('addMember')
                    ->label(__('Add member'))
                    ->icon('heroicon-m-user-plus')
                    ->visible(fn (): bool => $this->currentUserCanManageGroups() && ! $this->ownerGroupIsArchived())
                    ->form(AccessPickerOptions::grantForm(
                        'user_ids',
                        __('Users'),
                        fn (): array => $this->addableUserOptions(),
                        withNotes: false,
                    ))
                    ->action(function (array $data): void {
                        /** @var Group $group */
                        $group = $this->getOwnerRecord();
                        /** @var User|null $actor */
                        $actor = Filament::auth()->user();

                        $expiresAt = AccessPickerOptions::parseExpiresAt($data);

                        $service = app(GroupAccessService::class);

                        $users = User::query()
                            ->whereIn('id', $data['user_ids'])
                            ->get();

                        AccessPickerOptions::grantEach($users, function (User $user) use ($service, $group, $expiresAt, $actor): void {
                            $service->addUser(
                                group: $group,
                                user: $user,
                                expiresAt: $expiresAt,
                                actor: $actor,
                            );
                        });

                        $this->resetTable();
                    }),
            ])
            ->actions([
                Action::make('removeMember')
                    ->label(__('Remove'))
                    ->color('danger')
                    ->icon('heroicon-m-user-minus')
                    ->visible(fn (User $record): bool => $this->currentUserCanManageGroups()
                        && (Filament::auth()->user()?->mayActOnAdminAccountOf($record, reducesAccessIn: TenantScope::organizationId()) ?? false))
                    ->requiresConfirmation()
                    ->action(function (User $record): void {
                        /** @var Group $group */
                        $group = $this->getOwnerRecord();
                        /** @var User|null $actor */
                        $actor = Filament::auth()->user();

                        app(GroupAccessService::class)->removeUser(
                            group: $group,
                            user: $record,
                            actor: $actor,
                        );

                        $this->resetTable();
                    }),
            ]);
    }

    /**
     * Users who can be added to the owner group: excludes users that are
     * already active members.
     *
     * @return array<int|string, string>
     */
    private function addableUserOptions(): array
    {
        /** @var Group $group */
        $group = $this->getOwnerRecord();

        $activeMemberIds = $group->activeMembers()
            ->pluck('users.id')
            ->all();

        return AccessPickerOptions::users(
            User::query()
                // Group membership confers compartment access, so it carries the
                // same restriction as a direct grant (#254).
                ->manageableBy(Filament::auth()->user())
                ->whereNotIn('id', $activeMemberIds)
                // #489: only members of the organization of the group.
                ->whereHas('organizations', fn (Builder $query): Builder => $query->whereKey($group->organization_id))
        );
    }

    private function currentUserCanManageGroups(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can(Permission::GroupsManage->value);
    }

    private function ownerGroupIsArchived(): bool
    {
        /** @var Group $group */
        $group = $this->getOwnerRecord();

        return $group->isArchived();
    }
}
