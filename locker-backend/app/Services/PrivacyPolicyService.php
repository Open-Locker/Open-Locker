<?php

declare(strict_types=1);

namespace App\Services;

use App\Aggregates\PrivacyPolicyAggregate;
use App\Models\PrivacyPolicyVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The server's own privacy policy. It works like the terms in the admin panel
 * (one draft, publish, immutable versions), but nobody accepts it: users read
 * it, also before they sign in, and publishing sends no emails.
 */
class PrivacyPolicyService
{
    /**
     * The newest published version, or null while none has been published.
     */
    public function current(): ?PrivacyPolicyVersion
    {
        return PrivacyPolicyVersion::query()
            ->where('is_published', true)
            ->orderByDesc('version')
            ->first();
    }

    /**
     * Create the draft, or replace the content of the one that exists.
     */
    public function createDraft(string $content, ?User $actor = null): PrivacyPolicyVersion
    {
        return DB::transaction(function () use ($content, $actor): PrivacyPolicyVersion {
            $draft = PrivacyPolicyVersion::query()
                ->where('is_published', false)
                ->lockForUpdate()
                ->first();

            if ($draft) {
                $draft->update([
                    'content' => $content,
                    'created_by_user_id' => $actor?->id,
                ]);

                return $draft->refresh();
            }

            $nextVersion = ((int) PrivacyPolicyVersion::query()->max('version')) + 1;

            return PrivacyPolicyVersion::query()->create([
                'version' => $nextVersion,
                'content' => $content,
                'is_published' => false,
                'created_by_user_id' => $actor?->id,
            ]);
        });
    }

    public function updateDraft(PrivacyPolicyVersion $draft, string $content): PrivacyPolicyVersion
    {
        if ($draft->is_published) {
            throw new LogicException('Published privacy policy versions are immutable.');
        }

        $draft->update(['content' => $content]);

        return $draft->refresh();
    }

    /**
     * Publish the draft. It is the current version at once.
     */
    public function publishDraft(PrivacyPolicyVersion $draft, ?User $actor = null): PrivacyPolicyVersion
    {
        if ($draft->is_published) {
            throw new LogicException('This version is already published.');
        }

        PrivacyPolicyAggregate::retrieve(PrivacyPolicyAggregate::aggregateUuid())
            ->publishVersion(
                versionId: $draft->id,
                version: $draft->version,
                content: $draft->content,
                publishedByUserId: $actor?->id,
                publishedAt: now(),
            )
            ->persist();

        return $draft->refresh();
    }

    /**
     * Create a draft and publish it in one step.
     */
    public function publish(string $content, ?User $actor = null): PrivacyPolicyVersion
    {
        return $this->publishDraft($this->createDraft($content, $actor), $actor);
    }
}
