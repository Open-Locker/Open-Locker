<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\ApiErrorResource;
use App\Http\Resources\PrivacyPolicyResource;
use App\Services\PrivacyPolicyService;
use Illuminate\Http\JsonResponse;

class PrivacyPolicyController extends Controller
{
    public function __construct(private readonly PrivacyPolicyService $privacyPolicyService) {}

    /**
     * Return this server's current privacy policy.
     *
     * Public, so people can read it before they sign in (ADR-0090).
     *
     * @unauthenticated
     */
    public function current(): PrivacyPolicyResource|JsonResponse
    {
        $version = $this->privacyPolicyService->current();

        if (! $version) {
            return (new ApiErrorResource([
                'message' => __('No privacy policy available'),
            ]))->response()->setStatusCode(404);
        }

        return new PrivacyPolicyResource($version);
    }
}
