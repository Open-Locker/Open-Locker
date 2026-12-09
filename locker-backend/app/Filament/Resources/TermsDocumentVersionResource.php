<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\LegalDocumentType;
use App\Enums\Permission;
use App\Filament\Resources\TermsDocumentVersionResource\Pages;
use App\Filament\Support\LegalDocumentAdmin;
use App\Models\TermsDocumentVersion;
use App\Models\User;
use App\Services\TermsService;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class TermsDocumentVersionResource extends Resource
{
    protected static ?string $model = TermsDocumentVersion::class;

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?int $navigationSort = 10;

    public static function canAccess(): bool
    {
        // Legal / system configuration is admin-only (#95).
        return auth()->user()?->can(Permission::SystemConfigure->value) ?? false;
    }

    public static function getNavigationLabel(): string
    {
        return __('Terms and conditions');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Docs/Legal');
    }

    public static function getBreadcrumb(): string
    {
        return LegalDocumentType::Terms->label();
    }

    public static function getModelLabel(): string
    {
        return __('terms and conditions version');
    }

    public static function getPluralModelLabel(): string
    {
        return __('terms and conditions versions');
    }

    public static function form(Schema $form): Schema
    {
        return $form->schema([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['createdByUser', 'document']))
            ->defaultSort('version', 'desc')
            ->columns(LegalDocumentAdmin::columns([
                Tables\Columns\IconColumn::make('is_active')
                    ->boolean()
                    ->label(__('Active')),
            ]))
            ->actions(LegalDocumentAdmin::rowActions(
                updateDraft: fn (TermsDocumentVersion $record, string $content) => app(TermsService::class)->updateUnpublishedVersion($record, $content),
                publishDraft: fn (TermsDocumentVersion $record, ?User $actor) => app(TermsService::class)->publishDraftVersion($record, $actor),
                publishDescription: __('Publishing activates this version and keeps older versions immutable.'),
            ))
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTermsDocumentVersions::route('/'),
        ];
    }
}
