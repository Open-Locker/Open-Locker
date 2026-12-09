<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\PrivacyPolicyService;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * The public web page of the server's privacy policy (ADR-0090). Its URL is
 * the one for the app store listings, so each server has its own.
 */
class PrivacyPolicyPageController extends Controller
{
    public function __invoke(PrivacyPolicyService $privacyPolicyService): Response
    {
        $version = $privacyPolicyService->current();

        if (! $version) {
            return response()->view('privacy-policy', ['version' => null], 404);
        }

        return response()->view('privacy-policy', [
            'version' => $version,
            // Admin-written HTML: remove scripts, event handlers and unsafe URLs.
            'content' => Str::sanitizeHtml((string) $version->content),
        ]);
    }
}
