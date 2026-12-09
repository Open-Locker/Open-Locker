<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\TermsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The terms and conditions have a public page like the privacy policy, so
 * people can read them before they register, for example from a store listing.
 */
class TermsPublicPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_page_shows_the_active_version_without_login(): void
    {
        $terms = app(TermsService::class);
        $terms->publishNewVersion('<p>Old terms</p>');
        $terms->publishNewVersion('<h2>Rules</h2><p>Current terms</p>');
        $terms->createDraftVersion('<p>Draft terms</p>');

        $this->get('/terms-and-conditions')
            ->assertOk()
            ->assertSee('<title>Terms and conditions', false)
            ->assertSee('Version 2', false)
            ->assertSee('<h2>Rules</h2><p>Current terms</p>', false)
            ->assertDontSee('Old terms')
            ->assertDontSee('Draft terms');
    }

    public function test_page_removes_scripts_and_event_handlers(): void
    {
        app(TermsService::class)->publishNewVersion(
            '<p onclick="alert(1)">Text</p><script>alert(2)</script><a href="javascript:alert(3)">x</a>'
        );

        $this->get('/terms-and-conditions')
            ->assertOk()
            ->assertSee('Text')
            ->assertDontSee('<script>', false)
            ->assertDontSee('onclick', false)
            ->assertDontSee('javascript:', false);
    }

    public function test_page_answers_404_when_nothing_is_published(): void
    {
        app(TermsService::class)->createDraftVersion('<p>Draft terms</p>');

        $this->get('/terms-and-conditions')
            ->assertNotFound()
            ->assertSee('This server has not published terms and conditions yet.')
            ->assertDontSee('Draft terms');
    }

    public function test_page_is_german_for_a_german_browser(): void
    {
        app(TermsService::class)->publishNewVersion('<p>Text</p>');

        $this->withHeader('Accept-Language', 'de-DE,de;q=0.9')
            ->get('/terms-and-conditions')
            ->assertOk()
            ->assertSee('<title>Nutzungsbedingungen', false)
            ->assertSee('Version 1, veröffentlicht am', false);
    }
}
