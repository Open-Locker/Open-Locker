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

    /**
     * The row is locked and read again, so an edit cannot change a version
     * that another admin published after this draft was loaded.
     */
    public function updateDraft(PrivacyPolicyVersion $draft, string $content): PrivacyPolicyVersion
    {
        return DB::transaction(function () use ($draft, $content): PrivacyPolicyVersion {
            $current = PrivacyPolicyVersion::query()->lockForUpdate()->findOrFail($draft->id);

            if ($current->is_published) {
                throw new LogicException('Published privacy policy versions are immutable.');
            }

            $current->update(['content' => $content]);

            return $current;
        });
    }

    /**
     * Publish the draft. It is the current version at once. The row is locked
     * and read again, so the newest saved content is published, not the
     * content of a stale page.
     */
    public function publishDraft(PrivacyPolicyVersion $draft, ?User $actor = null): PrivacyPolicyVersion
    {
        return DB::transaction(function () use ($draft, $actor): PrivacyPolicyVersion {
            $current = PrivacyPolicyVersion::query()->lockForUpdate()->findOrFail($draft->id);

            if ($current->is_published) {
                throw new LogicException('This version is already published.');
            }

            PrivacyPolicyAggregate::retrieve(PrivacyPolicyAggregate::aggregateUuid())
                ->publishVersion(
                    versionId: $current->id,
                    version: $current->version,
                    content: $current->content,
                    publishedByUserId: $actor?->id,
                    publishedAt: now(),
                )
                ->persist();

            return $current->refresh();
        });
    }
}
