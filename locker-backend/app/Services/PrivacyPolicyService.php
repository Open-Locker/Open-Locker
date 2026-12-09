<?php

declare(strict_types=1);

namespace App\Services;

use App\Aggregates\PrivacyPolicyAggregate;
use App\Models\PrivacyPolicyVersion;
use App\Models\User;

/**
 * The server's own privacy policy (ADR-0090). Unlike the terms, nobody accepts
 * it: users read it, also before they sign in.
 */
class PrivacyPolicyService
{
    /**
     * The newest published version, or null while none has been published.
     */
    public function current(): ?PrivacyPolicyVersion
    {
        return PrivacyPolicyVersion::query()
            ->orderByDesc('version')
            ->first();
    }

    /**
     * Publish a new immutable version. It is the current one at once.
     */
    public function publish(string $content, ?User $actor = null): PrivacyPolicyVersion
    {
        $aggregate = PrivacyPolicyAggregate::retrieve(PrivacyPolicyAggregate::aggregateUuid());
        $version = $aggregate->nextVersion();

        $aggregate
            ->publishVersion(
                content: $content,
                publishedByUserId: $actor?->id,
                publishedAt: now(),
            )
            ->persist();

        return PrivacyPolicyVersion::query()->where('version', $version)->sole();
    }
}
