<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\PrivacyPolicyVersionResource\Pages\ListPrivacyPolicyVersions;
use App\Filament\Resources\TermsDocumentVersionResource\Pages\ListTermsDocumentVersions;
use App\Models\PrivacyPolicyVersion;
use App\Models\TermsDocumentVersion;
use App\Models\User;
use App\Services\PrivacyPolicyService;
use App\Services\TermsService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The terms and the privacy policy admin pages work the same way: create or
 * update one draft, publish it, and view published versions.
 */
class LegalDocumentAdminPagesTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->makeAdmin();

        return $admin;
    }

    public function test_admin_creates_a_privacy_policy_draft_and_publishes_it(): void
    {
        $admin = $this->admin();

        $page = Livewire::actingAs($admin)
            ->test(ListPrivacyPolicyVersions::class)
            ->callAction('createDraftVersion', data: ['content' => '<p>From the panel</p>'])
            ->assertHasNoActionErrors();

        $draft = PrivacyPolicyVersion::query()->sole();
        $this->assertFalse($draft->is_published);
        $this->getJson('/api/privacy-policy')->assertNotFound();

        $page->callAction(TestAction::make('publishDraft')->table($draft))
            ->assertHasNoActionErrors();

        $draft->refresh();
        $this->assertTrue($draft->is_published);
        $this->assertSame($admin->id, $draft->published_by_user_id);
        $this->getJson('/api/privacy-policy')->assertJsonPath('content', '<p>From the panel</p>');
    }

    public function test_admin_edits_a_privacy_policy_draft(): void
    {
        $draft = app(PrivacyPolicyService::class)->createDraft('<p>Old</p>');

        Livewire::actingAs($this->admin())
            ->test(ListPrivacyPolicyVersions::class)
            ->mountAction(TestAction::make('editDraft')->table($draft))
            ->fillForm(['content' => '<p>New</p>'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame('<p>New</p>', $draft->refresh()->content);
    }

    public function test_privacy_policy_rows_offer_view_when_published_and_edit_when_draft(): void
    {
        $service = app(PrivacyPolicyService::class);
        $published = $service->publish('<p>Published</p>');
        $draft = $service->createDraft('<p>Draft</p>');

        Livewire::actingAs($this->admin())
            ->test(ListPrivacyPolicyVersions::class)
            ->assertActionVisible(TestAction::make('view')->table($published))
            ->assertActionHidden(TestAction::make('editDraft')->table($published))
            ->assertActionHidden(TestAction::make('publishDraft')->table($published))
            ->assertActionHidden(TestAction::make('view')->table($draft))
            ->assertActionVisible(TestAction::make('editDraft')->table($draft))
            ->assertActionVisible(TestAction::make('publishDraft')->table($draft));
    }

    public function test_terms_draft_form_has_no_document_name(): void
    {
        Livewire::actingAs($this->admin())
            ->test(ListTermsDocumentVersions::class)
            ->callAction('createDraftVersion', data: ['content' => '<p>Terms</p>'])
            ->assertHasNoActionErrors();

        $this->assertSame('<p>Terms</p>', TermsDocumentVersion::query()->sole()->content);
    }

    public function test_terms_rows_offer_view_when_published_and_edit_when_draft(): void
    {
        $service = app(TermsService::class);
        $published = $service->publishNewVersion('<p>Published</p>');
        $draft = $service->createDraftVersion('<p>Draft</p>');

        Livewire::actingAs($this->admin())
            ->test(ListTermsDocumentVersions::class)
            ->assertActionVisible(TestAction::make('view')->table($published))
            ->assertActionHidden(TestAction::make('editDraft')->table($published))
            ->assertActionHidden(TestAction::make('view')->table($draft))
            ->assertActionVisible(TestAction::make('editDraft')->table($draft));
    }
}
