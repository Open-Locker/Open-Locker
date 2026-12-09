<?php

declare(strict_types=1);

namespace App\Projectors;

use App\Models\PrivacyPolicyVersion;
use App\StorableEvents\PrivacyPolicyVersionPublished;
use Illuminate\Support\Carbon;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

class PrivacyPolicyProjector extends Projector
{
    public function onPrivacyPolicyVersionPublished(PrivacyPolicyVersionPublished $event): void
    {
        PrivacyPolicyVersion::query()->updateOrCreate(
            ['id' => $event->versionId],
            [
                'version' => $event->version,
                'content' => $event->content,
                'is_published' => true,
                'published_at' => Carbon::parse($event->publishedAt),
                'published_by_user_id' => $event->publishedByUserId,
            ]
        );
    }

    public function resetState(): void
    {
        // Drafts are not events, so a replay must keep them.
        PrivacyPolicyVersion::query()->where('is_published', true)->delete();
    }
}
