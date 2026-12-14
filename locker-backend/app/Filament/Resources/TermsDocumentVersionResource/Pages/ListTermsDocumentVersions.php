<?php

declare(strict_types=1);

namespace App\Filament\Resources\TermsDocumentVersionResource\Pages;

use App\Enums\LegalDocumentType;
use App\Filament\Resources\TermsDocumentVersionResource;
use App\Filament\Support\LegalDocumentAdmin;
use App\Models\TermsDocumentVersion;
use App\Models\User;
use App\Services\TermsService;
use Filament\Resources\Pages\ListRecords;

class ListTermsDocumentVersions extends ListRecords
{
    protected static string $resource = TermsDocumentVersionResource::class;

    public function getTitle(): string
    {
        return LegalDocumentType::Terms->label();
    }

    protected function getHeaderActions(): array
    {
        return [
            LegalDocumentAdmin::createDraftAction(
                type: LegalDocumentType::Terms,
                createDraft: fn (string $content, ?User $actor) => app(TermsService::class)->createDraftVersion($content, $actor),
                latestContent: fn (): ?string => TermsDocumentVersion::query()->orderByDesc('version')->value('content'),
            ),
        ];
    }
}
