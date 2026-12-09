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
            self::Terms => __('Terms of use'),
            self::PrivacyPolicy => __('Privacy policy'),
        };
    }
}
