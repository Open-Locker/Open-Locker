<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\TermsDocumentVersion;
use App\Models\User;
use App\Services\OrganizationContext;
use App\Services\OrganizationMembershipService;
use App\Services\TermsService;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Test data for the mobile app's Maestro flows (mobile-app/.maestro).
 * Each run publishes a new terms version, so both users must accept again.
 * It also renames the terms document to "Terms of Use", which the flows check.
 */
class E2eTermsSeeder extends Seeder
{
    public const EMAILS = ['e2e-terms-accept@example.com', 'e2e-terms-logout@example.com'];

    public function run(): void
    {
        // A new terms version makes every user accept again and emails all of them.
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('E2eTermsSeeder runs only in the local and testing environments.');
        }

        // publishNewVersion() reuses an unpublished draft: it would replace the text and publish it.
        if (TermsDocumentVersion::query()->where('is_published', false)->exists()) {
            throw new RuntimeException('E2eTermsSeeder would overwrite the unpublished terms draft. Publish or delete it first.');
        }

        $organization = app(OrganizationContext::class)->require();

        foreach (self::EMAILS as $email) {
            if (User::query()->where('email', $email)->exists()) {
                continue;
            }

            $user = User::factory()->create([
                'first_name' => 'E2E',
                'last_name' => 'Terms',
                'email' => $email,
            ]);
            app(OrganizationMembershipService::class)->addMember($organization, $user);
        }

        app(TermsService::class)->publishNewVersion(
            'Terms of Use',
            '<h2>1. Scope</h2><p>These terms apply to all lockers run with Open Locker.</p>'
                .'<h2>2. Your duties</h2><ul><li>Close the compartment after use.</li><li>Do not store dangerous items.</li></ul>',
        );
    }
}
