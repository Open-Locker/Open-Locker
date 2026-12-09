<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\LegalDocumentType;
use App\Models\PrivacyPolicyVersion;
use Dedoc\Scramble\Attributes\SchemaName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PrivacyPolicyVersion
 */
#[SchemaName('PrivacyPolicy')]
class PrivacyPolicyResource extends JsonResource
{
    /**
     * @return array{type: LegalDocumentType, version: int, content: string, published_at: string}
     */
    public function toArray(Request $request): array
    {
        return [
            /** The app translates the document name from the type. */
            'type' => LegalDocumentType::PrivacyPolicy,
            'version' => $this->version,
            /** HTML written in the admin panel. Sanitize it before display. */
            'content' => $this->content,
            'published_at' => (string) $this->published_at?->toIso8601String(),
        ];
    }
}
