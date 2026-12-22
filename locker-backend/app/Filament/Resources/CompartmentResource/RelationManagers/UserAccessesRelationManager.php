<?php

declare(strict_types=1);

namespace App\Filament\Resources\CompartmentResource\RelationManagers;

use App\Enums\Permission;
use App\Exceptions\OrganizationMismatchException;
use App\Filament\Support\AccessPickerOptions;
use App\Models\Compartment;
use App\Models\CompartmentAccess;
use App\Models\User;
use App\Services\CompartmentAccessService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class UserAccessesRelationManager extends RelationManager
{
    protected static string $relationship = 'accesses';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Users');
    }

    public function form(Schema $form): Schema
    {
        return $form->schema([]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('id')
            ->modifyQueryUsing(function (Builder $query): Builder {
                /** @var Builder<CompartmentAccess> $query */
                return $query->active()->with(['user', 'grantedByUser']);
            })
            ->columns([
                Tables\Columns\TextColumn::make('user.email')
                    ->label(__('User'))
                    ->description(fn (CompartmentAccess $record): ?string => $record->user?->fullName())
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('granted_at')
                    ->label(__('Granted at'))
                    ->dateTime()
                    ->sortable(),
                Tables\Columns\TextColumn::make('granted_by_display_name')
                    ->label(__('Granted by'))
                    ->state(fn (CompartmentAccess $record): ?string => $record->grantedByUser?->fullName())
                    ->placeholder(__('System'))
                    ->toggleable(),
                Tables\Columns\TextColumn::make('expires_at')
                    ->label(__('Expires at'))
                    ->dateTime()
                    ->placeholder(__('Never'))
                    ->sortable(),
                Tables\Columns\TextColumn::make('notes')
                    ->label(__('Notes'))
                    ->limit(40)
                    ->toggleable(),
            ])
            ->headerActions([
                Action::make('grantAccess')
                    ->label(__('Grant user access'))
                    ->icon('heroicon-m-key')
                    ->visible(fn (): bool => $this->currentUserCanManageAccess())
                    ->form(AccessPickerOptions::grantForm(
                        'user_ids',
                        __('Users'),
                        fn (): array => $this->grantableUserOptions(),
                    ))
                    ->action(function (array $data): void {
                        /** @var Compartment $compartment */
                        $compartment = $this->getOwnerRecord();
                        /** @var User|null $actor */
                        $actor = Filament::auth()->user();

                        $expiresAt = AccessPickerOptions::parseExpiresAt($data);

                        $service = app(CompartmentAccessService::class);

                        $users = User::query()
                            ->whereIn('id', $data['user_ids'])
                            ->get();

                        try {
                            foreach ($users as $user) {
                                $service->grantAccess(
                                    user: $user,
                                    compartment: $compartment,
                                    expiresAt: $expiresAt,
                                    notes: $data['notes'] ?? null,
                                    actor: $actor,
                                );
                            }
                        } catch (OrganizationMismatchException $exception) {
                            AccessPickerOptions::notifyRefusedGrant($exception);
                        }

                        $this->resetTable();
                    }),
            ])
            ->actions([
                Action::make('revokeAccess')
                    ->label(__('Revoke'))
                    ->color('danger')
                    ->icon('heroicon-m-no-symbol')
                    ->visible(fn (): bool => $this->currentUserCanManageAccess())
                    ->requiresConfirmation()
                    ->action(function (CompartmentAccess $record): void {
                        /** @var Compartment $compartment */
                        $compartment = $this->getOwnerRecord();
                        /** @var User|null $actor */
                        $actor = Filament::auth()->user();

                        /** @var User $user */
                        $user = $record->user;

                        app(CompartmentAccessService::class)->revokeAccess(
                            user: $user,
                            compartment: $compartment,
                            actor: $actor,
                        );

                        $this->resetTable();
                    }),
            ]);
    }

    /**
     * Users who can be granted access to the owner compartment: excludes users
     * that already have active access to it.
     *
     * @return array<int|string, string>
     */
    private function grantableUserOptions(): array
    {
        /** @var Compartment $compartment */
        $compartment = $this->getOwnerRecord();

        return AccessPickerOptions::users(
            User::query()
                // The service refuses an admin target for anyone without
                // roles.manage, so do not offer one (#254).
                ->manageableBy(Filament::auth()->user())
                // #489: only members of the organization of the compartment.
                ->whereHas('organizations', fn (Builder $query): Builder => $query->whereKey($compartment->organization_id))
                ->whereDoesntHave(
                    'activeCompartmentAccesses',
                    fn (Builder $query): Builder => $query->where('compartment_id', $compartment->id)
                )
        );
    }

    private function currentUserCanManageAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can(Permission::CompartmentAccessManage->value);
    }
}
