<?php

declare(strict_types=1);

namespace App\Projectors;

use App\Aggregates\PrivacyPolicyAggregate;
use App\Models\PrivacyPolicyVersion;
use App\Models\User;
use App\StorableEvents\PrivacyPolicyVersionPublished;
use Illuminate\Support\Carbon;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

class PrivacyPolicyProjector extends Projector
{
    public function onPrivacyPolicyVersionPublished(PrivacyPolicyVersionPublished $event): void
    {
        // forceFill, because a replay must bring the row back under the ID
        // that the event names, and `id` is not mass assignable.
        PrivacyPolicyVersion::query()
            ->firstOrNew(['id' => $event->versionId])
            ->forceFill([
                'id' => $event->versionId,
                'version' => $event->version,
                'content' => $event->content,
                'is_published' => true,
                'published_at' => Carbon::parse($event->publishedAt),
                // The publisher may have been deleted since. The stored event
                // keeps the ID for the audit log; the row cannot point to it.
                'published_by_user_id' => $this->existingUserId($event->publishedByUserId),
            ])
            ->save();
    }

    public function resetState(?string $aggregateUuid = null): void
    {
        // A replay of another aggregate brings back none of these rows.
        if ($aggregateUuid !== null && $aggregateUuid !== PrivacyPolicyAggregate::aggregateUuid()) {
            return;
        }

        // Drafts are not events, so a replay must keep them.
        PrivacyPolicyVersion::query()->where('is_published', true)->delete();
    }

    private function existingUserId(?int $userId): ?int
    {
        return $userId !== null && User::query()->whereKey($userId)->exists() ? $userId : null;
    }
}
