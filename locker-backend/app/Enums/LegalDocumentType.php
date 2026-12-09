<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The legal documents a server publishes. Each type has its own admin page,
 * so admins do not name them. Clients translate the name from the type.
 */
enum LegalDocumentType: string
{
    /** Users must accept it before they use compartments. */
    case Terms = 'terms';

    /** Users only read it, also before they sign in. */
    case PrivacyPolicy = 'privacy_policy';

    public function label(): string
    {
        return match ($this) {
            self::Terms => __('Terms and conditions'),
            self::PrivacyPolicy => __('Privacy policy'),
        };
    }

    /**
     * Shown on the public page while the server has published no version.
     */
    public function notPublishedText(): string
    {
        return match ($this) {
            self::Terms => __('This server has not published terms and conditions yet.'),
            self::PrivacyPolicy => __('This server has not published a privacy policy yet.'),
        };
    }
}
