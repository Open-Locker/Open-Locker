<?php

declare(strict_types=1);

namespace App\Filament\Resources\PrivacyPolicyVersionResource\Pages;

use App\Enums\LegalDocumentType;
use App\Filament\Resources\PrivacyPolicyVersionResource;
use App\Filament\Support\LegalDocumentAdmin;
use App\Models\PrivacyPolicyVersion;
use App\Models\User;
use App\Services\PrivacyPolicyService;
use Filament\Resources\Pages\ListRecords;

class ListPrivacyPolicyVersions extends ListRecords
{
    protected static string $resource = PrivacyPolicyVersionResource::class;

    public function getTitle(): string
    {
        return LegalDocumentType::PrivacyPolicy->label();
    }

    protected function getHeaderActions(): array
    {
        return [
            LegalDocumentAdmin::createDraftAction(
                type: LegalDocumentType::PrivacyPolicy,
                createDraft: fn (string $content, ?User $actor) => app(PrivacyPolicyService::class)->createDraft($content, $actor),
                latestContent: fn (): ?string => PrivacyPolicyVersion::query()->orderByDesc('version')->value('content'),
            ),
        ];
    }
}
