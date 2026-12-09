<?php

declare(strict_types=1);

namespace App\Http\Resources;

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
     * @return array{version: int, content: string, published_at: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'version' => $this->version,
            /** HTML written in the admin panel. Sanitize it before display. */
            'content' => $this->content,
            // Only published versions reach the API, so published_at is set.
            'published_at' => (string) $this->published_at?->toIso8601String(),
        ];
    }
}
