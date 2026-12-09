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
            ['version' => $event->version],
            [
                'content' => $event->content,
                'published_at' => Carbon::parse($event->publishedAt),
                'published_by_user_id' => $event->publishedByUserId,
            ]
        );
    }

    public function resetState(): void
    {
        PrivacyPolicyVersion::query()->delete();
    }
}
