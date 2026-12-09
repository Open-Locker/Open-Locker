<?php

declare(strict_types=1);

namespace App\Aggregates;

use App\StorableEvents\PrivacyPolicyVersionPublished;
use Carbon\CarbonInterface;
use Ramsey\Uuid\Uuid;

/**
 * The server has exactly one privacy policy, so one aggregate holds all of its
 * versions and hands out the version numbers (ADR-0090).
 */
class PrivacyPolicyAggregate extends TransactionalAggregateRoot
{
    private int $nextVersion = 1;

    public static function aggregateUuid(): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'privacy-policy')->toString();
    }

    public function nextVersion(): int
    {
        return $this->nextVersion;
    }

    public function publishVersion(
        string $content,
        ?int $publishedByUserId,
        CarbonInterface $publishedAt,
    ): self {
        $this->recordThat(new PrivacyPolicyVersionPublished(
            version: $this->nextVersion,
            content: $content,
            publishedByUserId: $publishedByUserId,
            publishedAt: $publishedAt->toIso8601String(),
        ));

        return $this;
    }

    public function applyPrivacyPolicyVersionPublished(PrivacyPolicyVersionPublished $event): void
    {
        $this->nextVersion = $event->version + 1;
    }
}
