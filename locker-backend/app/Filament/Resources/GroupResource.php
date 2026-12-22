<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\Permission;
use App\Filament\Resources\GroupResource\Pages;
use App\Filament\Resources\GroupResource\RelationManagers\CompartmentAccessesRelationManager;
use App\Filament\Resources\GroupResource\RelationManagers\MembersRelationManager;
use App\Filament\Support\TenantScope;
use App\Models\Group;
use App\Services\GroupAccessService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class GroupResource extends Resource
{
    protected static ?string $model = Group::class;

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-user-group';

    protected static ?int $navigationSort = 20;

    public static function getNavigationGroup(): ?string
    {
        return __('Access management');
    }

    public static function getNavigationLabel(): string
    {
        return __('Groups');
    }

    public static function getModelLabel(): string
    {
        return __('Group');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Groups');
    }

    public static function canAccess(): bool
    {
        // Group management is admin-only; managers manage direct access only (#95).
        // Admin-only is expressed via the admin-exclusive `groups.manage` permission (#48).
        return auth()->user()?->can(Permission::GroupsManage->value) ?? false;
    }

    /**
     * ADR-0067 decision 17: only the groups of the tenant. A group of another
     * organization is not found, so its URLs return 404.
     *
     * @return Builder<Group>
     */
    public static function getEloquentQuery(): Builder
    {
        return TenantScope::apply(Group::query());
    }

    public static function form(Schema $form): Schema
    {
        // Name/description are set at creation via GroupCreated. v1 defines no
        // rename event, so editing them directly would drift from the event log
        // on replay — keep them read-only on edit.
        return $form->schema([
            Forms\Components\TextInput::make('name')
                ->label(__('Name'))
                ->required()
                ->maxLength(255)
                ->disabledOn('edit'),
            Forms\Components\Textarea::make('description')
                ->label(__('Description'))
                ->rows(3)
                ->maxLength(2000)
                ->disabledOn('edit'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('createdByUser'))
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label(__('Name'))
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('members_count')
                    ->label(__('Members'))
                    ->counts('members')
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_by')
                    ->label(__('Created by'))
                    ->state(fn (Group $record): ?string => $record->createdByUser?->fullName())
                    ->placeholder(__('System'))
                    ->toggleable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                // Archived groups are event-sourced retired groups (#106),
                // not deleted — hidden from the list by default, filterable back in.
                Tables\Filters\TernaryFilter::make('archived_at')
                    ->label(__('Archived'))
                    ->nullable()
                    ->trueLabel(__('Archived groups only'))
                    ->falseLabel(__('Active groups only'))
                    ->placeholder(__('All groups'))
                    ->default(false),
            ])
            ->actions([
                EditAction::make(),
                Action::make('archive')
                    ->label(__('Archive'))
                    ->icon('heroicon-o-archive-box')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(__('Archiving ends this group\'s access grants for members who have no other source of access. Membership and grant history are kept.'))
                    ->visible(fn (Group $record): bool => ! $record->isArchived())
                    ->action(function (Group $record): void {
                        app(GroupAccessService::class)->archiveGroup($record, Filament::auth()->user());
                    }),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            MembersRelationManager::class,
            CompartmentAccessesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListGroups::route('/'),
            'create' => Pages\CreateGroup::route('/create'),
            'edit' => Pages\EditGroup::route('/{record}/edit'),
        ];
    }
}
