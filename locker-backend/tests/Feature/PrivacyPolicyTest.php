<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\PrivacyPolicyVersionResource;
use App\Models\PrivacyPolicyVersion;
use App\Models\User;
use App\Services\PrivacyPolicyService;
use App\StorableEvents\PrivacyPolicyVersionPublished;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use LogicException;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\TestCase;

/**
 * Each server publishes its own privacy policy, readable without login.
 */
class PrivacyPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_endpoint_returns_404_when_no_privacy_policy_is_published(): void
    {
        $this->getJson('/api/privacy-policy')
            ->assertStatus(404)
            ->assertJsonStructure(['message']);
    }

    public function test_endpoint_returns_the_newest_version_without_authentication(): void
    {
        $service = app(PrivacyPolicyService::class);
        $service->publish('<p>First</p>');
        $service->publish('<p>Second</p>');

        $this->getJson('/api/privacy-policy')
            ->assertOk()
            ->assertJsonPath('type', 'privacy_policy')
            ->assertJsonPath('version', 2)
            ->assertJsonPath('content', '<p>Second</p>')
            ->assertJsonStructure(['version', 'content', 'published_at']);
    }

    public function test_publishing_numbers_versions_and_keeps_older_versions_unchanged(): void
    {
        $admin = User::factory()->create();
        $service = app(PrivacyPolicyService::class);

        $first = $service->publish('<p>First</p>', $admin);
        $second = $service->publish('<p>Second</p>', $admin);

        $this->assertSame(1, $first->version);
        $this->assertSame(2, $second->version);
        $this->assertSame('<p>First</p>', $first->refresh()->content);
        $this->assertSame($admin->id, $second->published_by_user_id);
        $this->assertSame(2, PrivacyPolicyVersion::query()->count());
    }

    public function test_publishing_records_an_audited_event_and_notifies_nobody(): void
    {
        Notification::fake();
        $admin = User::factory()->create();

        app(PrivacyPolicyService::class)->publish('<p>Text</p>', $admin);

        $stored = EloquentStoredEvent::query()
            ->where('event_class', PrivacyPolicyVersionPublished::class)
            ->sole();
        $this->assertSame(1, $stored->event_properties['version']);
        $this->assertSame($admin->id, $stored->event_properties['publishedByUserId']);
        Notification::assertNothingSent();
    }

    public function test_publishing_does_not_require_users_to_accept_anything(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('auth_token')->plainTextToken;

        app(PrivacyPolicyService::class)->publish('<p>Text</p>');

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('terms_current_accepted', true);
    }

    public function test_admin_page_needs_system_configure(): void
    {
        $member = User::factory()->create();
        $admin = User::factory()->create();
        $admin->makeAdmin();

        $this->actingAs($member);
        $this->assertFalse(PrivacyPolicyVersionResource::canAccess());

        $this->actingAs($admin);
        $this->assertTrue(PrivacyPolicyVersionResource::canAccess());
        $this->get(PrivacyPolicyVersionResource::getUrl('index'))->assertOk();
    }

    public function test_public_page_shows_the_newest_version_without_login(): void
    {
        $service = app(PrivacyPolicyService::class);
        $service->publish('<p>First text</p>');
        $service->publish('<h2>Controller</h2><p>Second text</p>');

        $this->get('/privacy-policy')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSee('<h2>Controller</h2>', escape: false)
            ->assertSee('Second text')
            ->assertDontSee('First text');
    }

    public function test_public_page_removes_scripts_and_event_handlers(): void
    {
        app(PrivacyPolicyService::class)->publish(
            '<p onclick="steal()">Text</p><script>alert(1)</script><a href="javascript:alert(2)">x</a>'
        );

        $response = $this->get('/privacy-policy')->assertOk();

        $response->assertSee('Text');
        $response->assertDontSee('<script>', escape: false);
        $response->assertDontSee('onclick', escape: false);
        $response->assertDontSee('javascript:', escape: false);
    }

    public function test_public_page_answers_404_when_nothing_is_published(): void
    {
        $this->get('/privacy-policy')
            ->assertNotFound()
            ->assertSee(__('This server has not published a privacy policy yet.'));
    }

    public function test_a_draft_stays_private_until_it_is_published(): void
    {
        $service = app(PrivacyPolicyService::class);
        $draft = $service->createDraft('<p>Draft</p>');

        $this->getJson('/api/privacy-policy')->assertNotFound();
        $this->get('/privacy-policy')->assertNotFound();

        $service->publishDraft($draft);

        $this->getJson('/api/privacy-policy')
            ->assertOk()
            ->assertJsonPath('version', 1)
            ->assertJsonPath('content', '<p>Draft</p>');
    }

    public function test_there_is_only_one_draft_at_a_time(): void
    {
        $service = app(PrivacyPolicyService::class);
        $first = $service->createDraft('<p>One</p>');
        $second = $service->createDraft('<p>Two</p>');

        $this->assertSame($first->id, $second->id);
        $this->assertSame('<p>Two</p>', $second->content);
        $this->assertSame(1, PrivacyPolicyVersion::query()->count());
    }

    public function test_the_next_draft_gets_the_next_version_number(): void
    {
        $service = app(PrivacyPolicyService::class);
        $service->publish('<p>One</p>');

        $this->assertSame(2, $service->createDraft('<p>Two</p>')->version);
    }

    public function test_a_published_version_cannot_be_edited_or_published_again(): void
    {
        $service = app(PrivacyPolicyService::class);
        $published = $service->publish('<p>Text</p>');

        try {
            $service->updateDraft($published, '<p>Changed</p>');
            $this->fail('A published version was edited.');
        } catch (LogicException) {
        }

        $this->expectException(LogicException::class);
        $service->publishDraft($published);
    }
}
