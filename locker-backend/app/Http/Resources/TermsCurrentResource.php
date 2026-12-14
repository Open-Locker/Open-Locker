<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\LegalDocumentType;
use Dedoc\Scramble\Attributes\SchemaName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

#[SchemaName('CurrentTerms')]
class TermsCurrentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** The app translates the document name from the type. */
            'type' => LegalDocumentType::Terms,
            /**
             * The translated name. Apps that read `type` do not need it.
             *
             * @var string
             */
            'document_name' => LegalDocumentType::Terms->label(),
            'version' => $this->resource->version,
            'content' => $this->resource->content,
            'published_at' => $this->resource->published_at,
            'current_accepted' => $this->resource->current_accepted,
        ];
    }
}
