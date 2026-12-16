<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\PrivacyPolicyVersionResource;
use App\Models\PrivacyPolicyVersion;
use App\Models\User;
use App\Projectors\PrivacyPolicyProjector;
use App\Services\PrivacyPolicyService;
use App\StorableEvents\PrivacyPolicyVersionPublished;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use LogicException;
use Spatie\EventSourcing\Projectionist;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\Support\PublishesPrivacyPolicy;
use Tests\TestCase;

/**
 * Each server publishes its own privacy policy, readable without login.
 */
class PrivacyPolicyTest extends TestCase
{
    use PublishesPrivacyPolicy;
    use RefreshDatabase;

    public function test_endpoint_returns_404_when_no_privacy_policy_is_published(): void
    {
        $this->getJson('/api/privacy-policy')
            ->assertStatus(404)
            ->assertJsonStructure(['message']);
    }

    public function test_endpoint_returns_the_newest_version_without_authentication(): void
    {
        self::publishPrivacyPolicy('<p>First</p>');
        self::publishPrivacyPolicy('<p>Second</p>');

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

        $first = self::publishPrivacyPolicy('<p>First</p>', $admin);
        $second = self::publishPrivacyPolicy('<p>Second</p>', $admin);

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

        self::publishPrivacyPolicy('<p>Text</p>', $admin);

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

        self::publishPrivacyPolicy('<p>Text</p>');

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
        self::publishPrivacyPolicy('<p>First text</p>');
        self::publishPrivacyPolicy('<h2>Controller</h2><p>Second text</p>');

        $this->get('/privacy-policy')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSee('<h2>Controller</h2>', escape: false)
            ->assertSee('Second text')
            ->assertDontSee('First text');
    }

    public function test_public_page_removes_scripts_and_event_handlers(): void
    {
        self::publishPrivacyPolicy(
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
        self::publishPrivacyPolicy('<p>One</p>');

        $this->assertSame(2, $service->createDraft('<p>Two</p>')->version);
    }

    public function test_a_published_version_cannot_be_edited_or_published_again(): void
    {
        $service = app(PrivacyPolicyService::class);
        $published = self::publishPrivacyPolicy('<p>Text</p>');

        try {
            $service->updateDraft($published, '<p>Changed</p>');
            $this->fail('A published version was edited.');
        } catch (LogicException) {
        }

        $this->expectException(LogicException::class);
        $service->publishDraft($published);
    }

    private function replayPrivacyPolicy(?string $aggregateUuid = null): void
    {
        app(Projectionist::class)->replay(
            collect([app(PrivacyPolicyProjector::class)]),
            aggregateUuid: $aggregateUuid,
        );
    }

    public function test_replay_keeps_a_version_whose_publisher_was_deleted(): void
    {
        $publisher = User::factory()->withoutOrganization()->create();
        $version = self::publishPrivacyPolicy('<p>Text</p>', $publisher);
        $publisher->delete();

        $this->replayPrivacyPolicy();

        $version->refresh();
        $this->assertTrue($version->is_published);
        $this->assertNull($version->published_by_user_id);
        $this->getJson('/api/privacy-policy')->assertJsonPath('content', '<p>Text</p>');
        // The stored event keeps the original publisher for the audit log.
        $this->assertSame(
            $publisher->id,
            EloquentStoredEvent::query()->sole()->event_properties['publishedByUserId'],
        );
    }

    public function test_replay_restores_created_by_and_created_at(): void
    {
        $publisher = User::factory()->create();
        $this->travelTo('2026-12-01 10:00:00');
        $version = self::publishPrivacyPolicy('<p>Text</p>', $publisher);
        $this->travelTo('2026-12-09 12:00:00');

        $this->replayPrivacyPolicy();

        $version->refresh();
        // The event does not name the draft's author, so the publisher stands
        // in for it, like the terms do.
        $this->assertSame($publisher->id, $version->created_by_user_id);
        $this->assertSame('2026-12-01 10:00:00', $version->created_at?->toDateTimeString());
    }

    public function test_replay_of_the_privacy_policy_aggregate_alone_keeps_author_and_created_at(): void
    {
        $author = User::factory()->withoutOrganization()->create();
        $publisher = User::factory()->withoutOrganization()->create();
        $service = app(PrivacyPolicyService::class);

        $this->travelTo('2026-12-01 10:00:00');
        $draft = $service->createDraft('<p>Text</p>', $author);
        $this->travelTo('2026-12-02 10:00:00');
        $service->publishDraft($draft, $publisher);
        $this->travelTo('2026-12-09 12:00:00');

        $this->replayPrivacyPolicy(aggregateUuid: EloquentStoredEvent::query()->sole()->aggregate_uuid);

        $version = PrivacyPolicyVersion::query()->sole();
        $this->assertSame('<p>Text</p>', $version->content);
        $this->assertSame($author->id, $version->created_by_user_id);
        $this->assertSame('2026-12-01 10:00:00', $version->created_at?->toDateTimeString());
    }

    public function test_replay_of_another_aggregate_keeps_the_policy(): void
    {
        self::publishPrivacyPolicy('<p>Text</p>');

        $this->replayPrivacyPolicy(aggregateUuid: '00000000-0000-0000-0000-000000000001');

        $this->getJson('/api/privacy-policy')->assertJsonPath('content', '<p>Text</p>');
    }

    public function test_publish_uses_the_draft_content_saved_last(): void
    {
        $service = app(PrivacyPolicyService::class);
        $staleDraft = $service->createDraft('<p>Old</p>');

        // Another admin saves the draft after this page was loaded.
        $service->updateDraft(PrivacyPolicyVersion::query()->findOrFail($staleDraft->id), '<p>New</p>');
        $service->publishDraft($staleDraft);

        $this->getJson('/api/privacy-policy')->assertJsonPath('content', '<p>New</p>');
    }

    public function test_a_stale_draft_cannot_be_edited_after_another_admin_published_it(): void
    {
        $service = app(PrivacyPolicyService::class);
        $staleDraft = $service->createDraft('<p>Published text</p>');
        $service->publishDraft(PrivacyPolicyVersion::query()->findOrFail($staleDraft->id));

        try {
            $service->updateDraft($staleDraft, '<p>Changed</p>');
            $this->fail('A published version was edited through a stale draft.');
        } catch (LogicException) {
        }

        $this->getJson('/api/privacy-policy')->assertJsonPath('content', '<p>Published text</p>');
    }
}
