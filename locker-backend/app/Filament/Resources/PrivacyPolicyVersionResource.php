<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\Permission;
use App\Filament\Resources\PrivacyPolicyVersionResource\Pages;
use App\Models\PrivacyPolicyVersion;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/**
 * Versions of the server's privacy policy (ADR-0090). Published versions are
 * immutable, so the page only lists them and publishes new ones.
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
            ->modifyQueryUsing(fn (Builder $query) => $query->with('publishedByUser'))
            ->defaultSort('version', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('version')
                    ->label(__('Version'))
                    ->badge()
                    ->sortable(),
                Tables\Columns\TextColumn::make('published_at')
                    ->label(__('Published at'))
                    ->dateTime()
                    ->sortable(),
                Tables\Columns\TextColumn::make('published_by_display_name')
                    ->label(__('Published by'))
                    ->state(fn (PrivacyPolicyVersion $record): ?string => $record->publishedByUser?->fullName())
                    ->placeholder('-'),
            ])
            ->actions([
                Action::make('view')
                    ->label(__('View'))
                    ->icon('heroicon-o-eye')
                    ->modalHeading(fn (PrivacyPolicyVersion $record): string => __('Privacy policy').' · '.__('Version').' '.$record->version)
                    ->modalContent(fn (PrivacyPolicyVersion $record): HtmlString => new HtmlString(
                        '<div class="fi-prose">'.str((string) $record->content)->sanitizeHtml().'</div>'
                    ))
                    ->modalSubmitAction(false),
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
