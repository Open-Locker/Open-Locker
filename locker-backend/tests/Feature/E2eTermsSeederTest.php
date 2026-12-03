<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\TermsDocumentVersion;
use App\Models\User;
use Database\Seeders\E2eTermsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class E2eTermsSeederTest extends TestCase
{
    use RefreshDatabase;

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
