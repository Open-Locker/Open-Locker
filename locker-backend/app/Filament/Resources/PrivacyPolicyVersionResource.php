<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\LegalDocumentType;
use App\Enums\Permission;
use App\Filament\Resources\PrivacyPolicyVersionResource\Pages;
use App\Filament\Support\LegalDocumentActions;
use App\Models\PrivacyPolicyVersion;
use App\Models\User;
use App\Services\PrivacyPolicyService;
use Filament\Actions\Action;
use Filament\Forms\Components\RichEditor;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Versions of the server's privacy policy. The page works like the terms
 * page: one draft, publish it, view published versions.
 */
class PrivacyPolicyVersionResource extends Resource
{
    protected static ?string $model = PrivacyPolicyVersion::class;

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-shield-check';

    protected static ?int $navigationSort = 11;

    public static function canAccess(): bool
    {
        return auth()->user()?->can(Permission::SystemConfigure->value) ?? false;
    }

    public static function getNavigationLabel(): string
    {
        return __('Privacy policy');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Docs/Legal');
    }

    public static function getBreadcrumb(): string
    {
        return LegalDocumentType::PrivacyPolicy->label();
    }

    public static function getModelLabel(): string
    {
        return __('privacy policy version');
    }

    public static function getPluralModelLabel(): string
    {
        return __('privacy policy versions');
    }

    public static function form(Schema $form): Schema
    {
        return $form->schema([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['createdByUser', 'publishedByUser']))
            ->defaultSort('version', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('version')
                    ->label(__('Version'))
                    ->badge()
                    ->sortable(),
                Tables\Columns\IconColumn::make('is_published')
                    ->boolean()
                    ->label(__('Published')),
                Tables\Columns\TextColumn::make('created_by_display_name')
                    ->label(__('Created by'))
                    ->state(fn (PrivacyPolicyVersion $record): ?string => ($record->publishedByUser ?? $record->createdByUser)?->fullName())
                    ->placeholder('-'),
                Tables\Columns\TextColumn::make('published_at')
                    ->label(__('Published at'))
                    ->dateTime()
                    ->placeholder('-')
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->label(__('Created at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->actions([
                LegalDocumentActions::view(),
                Action::make('editDraft')
                    ->label(__('Edit draft'))
                    ->icon('heroicon-o-pencil-square')
                    ->slideOver()
                    ->visible(fn (PrivacyPolicyVersion $record): bool => ! $record->is_published)
                    ->form([
                        RichEditor::make('content')
                            ->label(__('Content'))
                            ->required()
                            ->columnSpanFull(),
                    ])
                    ->fillForm(fn (PrivacyPolicyVersion $record): array => [
                        'content' => (string) $record->content,
                    ])
                    ->action(function (PrivacyPolicyVersion $record, array $data, PrivacyPolicyService $privacyPolicyService): void {
                        try {
                            $privacyPolicyService->updateDraft($record, (string) $data['content']);
                        } catch (Throwable $e) {
                            Notification::make()
                                ->title(__('Draft update failed'))
                                ->body($e->getMessage())
                                ->danger()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title(__('Draft updated'))
                            ->success()
                            ->send();
                    }),
                Action::make('publishDraft')
                    ->label(__('Publish'))
                    ->icon('heroicon-o-paper-airplane')
                    ->color('success')
                    ->visible(fn (PrivacyPolicyVersion $record): bool => ! $record->is_published)
                    ->requiresConfirmation()
                    ->modalHeading(__('Publish this draft version?'))
                    ->modalDescription(__('The app and the public page show the newest published version to everyone, also before sign-in. Published versions cannot be changed. Users do not need to accept it.'))
                    ->action(function (PrivacyPolicyVersion $record, PrivacyPolicyService $privacyPolicyService): void {
                        $actor = Auth::user();

                        try {
                            $privacyPolicyService->publishDraft(
                                draft: $record,
                                actor: $actor instanceof User ? $actor : null,
                            );
                        } catch (Throwable $e) {
                            Notification::make()
                                ->title(__('Publish failed'))
                                ->body($e->getMessage())
                                ->danger()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title(__('Version published'))
                            ->success()
                            ->send();
                    }),
            ])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPrivacyPolicyVersions::route('/'),
        ];
    }
}
