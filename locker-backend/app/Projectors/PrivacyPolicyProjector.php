<?php

declare(strict_types=1);

namespace App\Projectors;

use App\Models\PrivacyPolicyVersion;
use App\Models\User;
use App\StorableEvents\PrivacyPolicyVersionPublished;
use Illuminate\Support\Carbon;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

class PrivacyPolicyProjector extends Projector
{
    public function onPrivacyPolicyVersionPublished(PrivacyPolicyVersionPublished $event): void
    {
        $publisherId = $this->existingUserId($event->publishedByUserId);
        $publishedAt = Carbon::parse($event->publishedAt);
        $row = PrivacyPolicyVersion::query()->firstOrNew(['id' => $event->versionId]);

        if (! $row->exists) {
            // A replay brings the row back. The event does not name the
            // draft's author, so the publisher stands in, like for the terms.
            // After a replay into a fresh database, move the ID sequence past
            // these rows (setval) before the next draft is created.
            $row->forceFill([
                'created_by_user_id' => $publisherId,
                'created_at' => $publishedAt,
            ]);
        }

        // forceFill, because a replay must bring the row back under the ID
        // that the event names, and `id` is not mass assignable.
        $row
            ->forceFill([
                'id' => $event->versionId,
                'version' => $event->version,
                'content' => $event->content,
                'is_published' => true,
                'published_at' => $publishedAt,
                // The publisher may have been deleted since. The stored event
                // keeps the ID for the audit log; the row cannot point to it.
                'published_by_user_id' => $publisherId,
            ])
            ->save();
    }

    public function resetState(?string $aggregateUuid = null): void
    {
        // Only a full replay starts from empty rows. A replay of one aggregate
        // must keep them: another aggregate brings none back, and the privacy
        // policy aggregate rewrites its rows in place by event ID.
        if ($aggregateUuid !== null) {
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
