<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\LegalDocumentType;
use App\Models\PrivacyPolicyVersion;
use App\Models\TermsDocumentVersion;
use App\Services\PrivacyPolicyService;
use App\Services\TermsService;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Public web pages of the server's legal documents. Their URLs are the ones
 * for the app store listings, so each server has its own. People can read
 * them without an account.
 */
class LegalDocumentPageController extends Controller
{
    public function privacyPolicy(PrivacyPolicyService $privacyPolicyService): Response
    {
        return $this->page(LegalDocumentType::PrivacyPolicy, $privacyPolicyService->current());
    }

    public function terms(TermsService $termsService): Response
    {
        return $this->page(LegalDocumentType::Terms, $termsService->activeVersion());
    }

    private function page(LegalDocumentType $type, PrivacyPolicyVersion|TermsDocumentVersion|null $version): Response
    {
        if (! $version) {
            return response()->view('legal-document', ['type' => $type, 'version' => null], 404);
        }

        return response()->view('legal-document', [
            'type' => $type,
            'version' => $version,
            // Admin-written HTML: remove scripts, event handlers and unsafe URLs.
            'content' => Str::sanitizeHtml((string) $version->content),
        ]);
    }
}
