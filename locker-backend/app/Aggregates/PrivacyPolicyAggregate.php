<?php

declare(strict_types=1);

namespace App\Aggregates;

use App\StorableEvents\PrivacyPolicyVersionPublished;
use Carbon\CarbonInterface;
use LogicException;
use Ramsey\Uuid\Uuid;

/**
 * The server has exactly one privacy policy, so one aggregate holds all of its
 * published versions and keeps their numbers in sequence.
 */
class PrivacyPolicyAggregate extends TransactionalAggregateRoot
{
    private int $nextVersion = 1;

    /** @var array<int, bool> */
    private array $publishedVersionIds = [];

    public static function aggregateUuid(): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'privacy-policy')->toString();
    }

    public function publishVersion(
        int $versionId,
        int $version,
        string $content,
        ?int $publishedByUserId,
        CarbonInterface $publishedAt,
    ): self {
        if (isset($this->publishedVersionIds[$versionId])) {
            throw new LogicException('This privacy policy version has already been published.');
        }

        if ($version !== $this->nextVersion) {
            throw new LogicException('Privacy policy version sequence mismatch.');
        }

        $this->recordThat(new PrivacyPolicyVersionPublished(
            versionId: $versionId,
            version: $version,
            content: $content,
            publishedByUserId: $publishedByUserId,
            publishedAt: $publishedAt->toIso8601String(),
        ));

        return $this;
    }

    public function applyPrivacyPolicyVersionPublished(PrivacyPolicyVersionPublished $event): void
    {
        $this->publishedVersionIds[$event->versionId] = true;
        $this->nextVersion = $event->version + 1;
    }
}
