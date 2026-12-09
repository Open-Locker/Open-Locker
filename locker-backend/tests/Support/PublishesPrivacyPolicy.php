<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\PrivacyPolicyVersion;
use App\Models\User;
use App\Services\PrivacyPolicyService;

/**
 * Test setup only. The app always publishes a draft that an admin saved, so
 * it has no one-step publish that could replace another admin's draft.
 */
trait PublishesPrivacyPolicy
{
    protected static function publishPrivacyPolicy(string $content, ?User $actor = null): PrivacyPolicyVersion
    {
        $service = app(PrivacyPolicyService::class);

        return $service->publishDraft($service->createDraft($content, $actor), $actor);
    }
}
