<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\TermsDocumentVersion;
use App\Models\User;
use App\Services\OrganizationContext;
use App\Services\TermsService;
use Database\Seeders\E2eTermsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\TestCase;

class E2eTermsSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_seeds_the_users_and_publishes_new_terms_in_local_and_testing(): void
    {
        Notification::fake();

        // The second pass also proves a rerun neither duplicates users nor keeps the old version.
        foreach (['local', 'testing'] as $environment) {
            $this->app['env'] = $environment;
            $previousVersionId = app(TermsService::class)->activeVersion()?->id;

            $this->app->make(E2eTermsSeeder::class)->run();

            $this->assertSame(2, User::query()->whereIn('email', E2eTermsSeeder::EMAILS)->count());
            $this->assertEqualsCanonicalizing(
                E2eTermsSeeder::EMAILS,
                app(OrganizationContext::class)->require()->members()->pluck('email')->all(),
            );

            $activeVersion = app(TermsService::class)->activeVersion();
            $this->assertNotNull($activeVersion);
            $this->assertNotSame($previousVersionId, $activeVersion->id, 'Each run must publish a new terms version.');
            $this->assertSame('Terms of Use', $activeVersion->document?->name);
        }
    }

    public function test_it_refuses_to_overwrite_an_unpublished_terms_draft(): void
    {
        $draft = app(TermsService::class)->createDraftVersion('Terms', '<p>Admin draft</p>');

        $this->assertThrows(
            fn () => $this->app->make(E2eTermsSeeder::class)->run(),
            RuntimeException::class,
            'E2eTermsSeeder would overwrite the unpublished terms draft. Publish or delete it first.',
        );
        $this->assertSame('<p>Admin draft</p>', $draft->refresh()->content);
        $this->assertFalse($draft->is_published);
        $this->assertSame(0, User::query()->whereIn('email', E2eTermsSeeder::EMAILS)->count());
    }

    public function test_it_refuses_to_run_outside_local_and_testing(): void
    {
        foreach (['production', 'staging'] as $environment) {
            $this->app['env'] = $environment;

            // Not $this->seed(): db:seed asks for confirmation in production.
            $this->assertThrows(
                fn () => $this->app->make(E2eTermsSeeder::class)->run(),
                RuntimeException::class,
                'E2eTermsSeeder runs only in the local and testing environments.',
            );
            $this->assertSame(0, TermsDocumentVersion::query()->count());
            $this->assertSame(0, User::query()->whereIn('email', E2eTermsSeeder::EMAILS)->count());
        }
    }
}
