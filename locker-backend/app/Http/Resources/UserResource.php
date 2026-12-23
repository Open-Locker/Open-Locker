<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\User;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\SchemaName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property User $resource
 */
#[SchemaName('User')]
class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array{
     *     id: int,
     *     first_name: string,
     *     last_name: string|null,
     *     email: string,
     *     email_verified_at: CarbonImmutable|null,
     *     is_admin: bool,
     *     terms_last_accepted_version: int|null,
     *     terms_current_version: int|null,
     *     terms_current_accepted: bool,
     *     created_at: CarbonImmutable|null,
     *     updated_at: CarbonImmutable|null
     * }
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'first_name' => $this->resource->first_name,
            'last_name' => $this->resource->last_name,
            'email' => $this->resource->email,
            'email_verified_at' => $this->resource->email_verified_at,
            'is_admin' => $this->resource->isPlatformAdmin(),
            'terms_last_accepted_version' => $this->resource->latestAcceptedTermsVersion(),
            'terms_current_version' => $this->resource->currentTermsVersion(),
            'terms_current_accepted' => $this->resource->hasAcceptedCurrentTerms(),
            'created_at' => $this->resource->created_at,
            'updated_at' => $this->resource->updated_at,
        ];
    }
}
