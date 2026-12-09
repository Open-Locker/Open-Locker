<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\LegalDocumentType;
use App\Enums\Permission;
use App\Filament\Resources\PrivacyPolicyVersionResource\Pages;
use App\Filament\Support\LegalDocumentAdmin;
use App\Models\PrivacyPolicyVersion;
use App\Models\User;
use App\Services\PrivacyPolicyService;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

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
            ->modifyQueryUsing(fn (Builder $query) => $query->with('createdByUser'))
            ->defaultSort('version', 'desc')
            ->columns(LegalDocumentAdmin::columns())
            ->actions(LegalDocumentAdmin::rowActions(
                updateDraft: fn (PrivacyPolicyVersion $record, string $content) => app(PrivacyPolicyService::class)->updateDraft($record, $content),
                publishDraft: fn (PrivacyPolicyVersion $record, ?User $actor) => app(PrivacyPolicyService::class)->publishDraft($record, $actor),
                publishDescription: __('The app and the public page show the newest published version to everyone, also before sign-in. Published versions cannot be changed. Users do not need to accept it.'),
            ))
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPrivacyPolicyVersions::route('/'),
        ];
    }
}
