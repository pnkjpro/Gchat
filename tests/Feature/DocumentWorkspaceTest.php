<?php

namespace Tests\Feature;

use App\Livewire\Chat;
use App\Livewire\DocumentWorkspace;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class DocumentWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;

    private User $bob;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->alice = User::factory()->create();
        $this->bob = User::factory()->create();
        $this->conversation = Conversation::create(['participant_one_id' => $this->alice->id, 'participant_two_id' => $this->bob->id]);
        $this->actingAs($this->alice);
    }

    private function workspace(): Testable
    {
        return Livewire::test(DocumentWorkspace::class, ['conversationId' => $this->conversation->id]);
    }

    private function document(array $attributes = []): Document
    {
        return Document::factory()->create(array_merge([
            'conversation_id' => $this->conversation->id,
            'user_id' => $this->alice->id,
        ], $attributes));
    }

    private function block(string $type, string $text, bool $checked = false): array
    {
        return ['id' => (string) Str::uuid(), 'type' => $type, 'text' => $text, 'checked' => $checked];
    }

    public function test_documents_are_available_on_the_revealed_shelf_only(): void
    {
        Livewire::test(Chat::class)->call('selectConversation', $this->conversation->id)
            ->assertDontSee('Documents')->call('selectLibraryTab', 'documents')->assertForbidden();

        Livewire::test(Chat::class)->call('selectConversation', $this->conversation->id)
            ->call('revealHistory')->call('selectLibraryTab', 'documents')
            ->assertSeeLivewire(DocumentWorkspace::class)->assertSee('Create a document')
            ->assertDontSee('A thought, a hello, a little something')
            ->call('concealHistory')->assertDontSee('Documents');
    }

    public function test_document_creation_saves_blocks_category_and_normalized_unique_tags(): void
    {
        $blocks = [$this->block('heading', 'Weekend ideas'), $this->block('paragraph', 'Walk in the park')];

        $workspace = $this->workspace()->call('newDocument')->assertSet('visibility', 'personal')
            ->set('title', '  Weekend plan  ')->set('category', '  Plans  ')
            ->set('tagsInput', ' Travel, ideas, travel, , 0 ')->set('blocks', $blocks)
            ->call('saveDocument')->assertHasNoErrors()->assertSee('Document saved.');

        $document = Document::sole();
        $this->assertSame($this->alice->id, $document->user_id);
        $this->assertSame($this->conversation->id, $document->conversation_id);
        $this->assertSame('Weekend plan', $document->title);
        $this->assertSame('Plans', $document->category);
        $this->assertSame(['travel', 'ideas', '0'], $document->tags);
        $this->assertSame($blocks, $document->blocks);
        $this->assertSame(1, $document->version);
        $workspace->call('closeDocument')->call('openDocument', $document->id)
            ->assertSet('title', 'Weekend plan')->assertSet('blocks', $blocks)->assertSet('tagsInput', 'travel, ideas, 0');
    }

    public function test_blocks_can_be_added_reordered_removed_and_rendered_as_a_safe_reading_preview(): void
    {
        $workspace = $this->workspace()->call('newDocument')->set('title', 'A page of blocks');
        foreach (array_slice(Document::BLOCK_TYPES, 1) as $type) {
            $workspace->call('addBlock', $type);
        }
        $workspace->set('blocks.0.text', 'A paragraph')->set('blocks.1.text', 'A heading')
            ->set('blocks.2.text', "First bullet\nSecond bullet")->set('blocks.3.text', "First step\nSecond step")
            ->set('blocks.4.text', 'Pack the bag')->set('blocks.4.checked', true)
            ->set('blocks.5.text', 'A good thought')->set('blocks.6.text', '<script>alert(1)</script>')
            ->call('moveBlock', 1, -1)->assertSet('blocks.0.type', 'heading')
            ->call('saveDocument')->assertHasNoErrors()->call('togglePreview')
            ->assertSeeHtml('<h2>A heading</h2>')->assertSeeHtml('<li>First bullet</li>')
            ->assertSeeHtml('<li>Second step</li>')->assertSee('Pack the bag')->assertSee('A good thought')
            ->assertSeeHtml('&lt;script&gt;alert(1)&lt;/script&gt;')->assertDontSeeHtml('<script>alert(1)</script>')
            ->call('togglePreview')->call('removeBlock', 6)->call('saveDocument')->assertHasNoErrors();

        $this->assertCount(6, Document::sole()->blocks);
        $this->assertSame('heading', Document::sole()->blocks[0]['type']);
        $this->assertTrue(Document::sole()->blocks[4]['checked']);
    }

    public function test_personal_document_content_and_metadata_are_hidden_from_the_other_participant(): void
    {
        $document = $this->document(['title' => 'Secret plan', 'category' => 'Secret category', 'tags' => ['secrettag']]);
        $aliceDraft = $this->workspace()->call('openDocument', $document->id)->set('title', 'Stolen edit');
        $this->actingAs($this->bob);

        $this->workspace()->assertDontSee('Secret plan')->assertDontSee('Secret category')->assertDontSee('secrettag')
            ->set('search', 'Secret')->assertDontSee('Secret plan');
        $this->workspace()->call('openDocument', $document->id)->assertNotFound();
        $aliceDraft->call('saveDocument')->assertNotFound();

        $this->assertDatabaseHas('documents', ['id' => $document->id, 'title' => 'Secret plan', 'version' => 1]);
    }

    public function test_private_documents_can_be_edited_by_both_people_but_only_the_creator_controls_visibility_and_deletion(): void
    {
        $document = $this->document(['visibility' => 'private']);
        $this->actingAs($this->bob);
        $workspace = $this->workspace()->call('openDocument', $document->id)->assertSet('ownsDocument', false)
            ->set('title', 'Our updated plan')->set('category', 'Together')->set('tagsInput', 'shared')
            ->call('saveDocument')->assertHasNoErrors();

        $this->assertDatabaseHas('documents', ['id' => $document->id, 'title' => 'Our updated plan', 'version' => 2, 'user_id' => $this->alice->id]);
        $workspace->call('deleteDocument')->assertForbidden();
        $this->workspace()->call('openDocument', $document->id)->set('visibility', 'personal')->call('saveDocument')->assertForbidden();
        $this->assertModelExists($document);

        $this->actingAs($this->alice);
        $this->workspace()->call('openDocument', $document->id)->assertSee('Our updated plan')
            ->set('visibility', 'personal')->call('saveDocument')->assertHasNoErrors();
        $this->actingAs($this->bob);
        $this->workspace()->assertDontSee('Our updated plan');
    }

    public function test_a_stale_shared_draft_cannot_overwrite_a_newer_save_or_recreate_a_deleted_page(): void
    {
        $document = $this->document(['visibility' => 'private']);
        $aliceDraft = $this->workspace()->call('openDocument', $document->id)->set('title', 'Alice unsaved draft');
        $this->actingAs($this->bob);
        $this->workspace()->call('openDocument', $document->id)->set('title', 'Latest plan')->call('saveDocument')->assertHasNoErrors();
        $this->actingAs($this->alice);

        $aliceDraft->call('saveDocument')->assertHasErrors('document')->assertSet('title', 'Alice unsaved draft')
            ->assertSee('This document changed since you opened it. Copy your edits before reloading the latest version.');
        $this->assertDatabaseHas('documents', ['id' => $document->id, 'title' => 'Latest plan', 'version' => 2]);
        $aliceDraft->call('deleteDocument')->assertHasErrors('document');
        $this->workspace()->call('openDocument', $document->id)->call('deleteDocument')->assertHasNoErrors();
        $this->assertModelMissing($document);
        $aliceDraft->call('saveDocument')->assertNotFound();
        $this->assertDatabaseCount('documents', 0);
    }

    public function test_visibility_revocation_denies_an_already_open_shared_document(): void
    {
        $document = $this->document(['visibility' => 'private']);
        $this->actingAs($this->bob);
        $bobDraft = $this->workspace()->call('openDocument', $document->id)->set('title', 'Old access');
        $this->actingAs($this->alice);
        $this->workspace()->call('openDocument', $document->id)->set('visibility', 'personal')->call('saveDocument')->assertHasNoErrors();
        $this->actingAs($this->bob);

        $bobDraft->call('saveDocument')->assertNotFound();

        $this->assertDatabaseHas('documents', ['id' => $document->id, 'title' => 'A little plan', 'visibility' => 'personal']);
    }

    public function test_search_category_tag_and_visibility_filters_can_be_combined_and_cleared(): void
    {
        $this->workspace()->call('newDocument')->set('title', 'Trip itinerary')->set('visibility', 'private')
            ->set('category', 'Travel')->set('tagsInput', 'weekend, trip')->set('blocks', [$this->block('paragraph', 'Visit the lake')])->call('saveDocument');
        $this->workspace()->call('newDocument')->set('title', 'Personal packing')->set('category', 'Travel')->set('tagsInput', 'weekend')->call('saveDocument');
        $this->workspace()->call('newDocument')->set('title', 'Dinner menu')->set('category', 'Home')->set('tagsInput', 'food')->call('saveDocument');

        $workspace = $this->workspace()->set('search', 'LAKE')->assertSee('Trip itinerary')->assertDontSee('Personal packing')
            ->set('search', '')->set('categoryFilter', 'Travel')->assertSee('Trip itinerary')->assertSee('Personal packing')->assertDontSee('Dinner menu')
            ->set('tagFilter', 'weekend')->set('visibilityFilter', 'private')->assertSee('Trip itinerary')->assertDontSee('Personal packing')
            ->set('tagFilter', 'food')->assertDontSee('Trip itinerary')
            ->set('categoryFilter', '')->set('tagFilter', '')->set('visibilityFilter', '')->assertSee('Dinner menu');

        $this->assertDatabaseCount('documents', 3);
    }

    public function test_filter_changes_reset_document_pagination(): void
    {
        Document::factory()->count(13)->create(['conversation_id' => $this->conversation->id, 'user_id' => $this->alice->id]);

        $this->workspace()->call('nextPage', 'documentsPage')->assertSet('paginators.documentsPage', 2)
            ->set('search', 'plan')->assertSet('paginators.documentsPage', 1);
    }

    public function test_other_conversations_and_outsiders_cannot_open_or_change_documents(): void
    {
        $document = $this->document(['visibility' => 'private']);
        $outsider = User::factory()->create();
        $otherConversation = Conversation::create(['participant_one_id' => $this->alice->id, 'participant_two_id' => $outsider->id]);
        Livewire::test(DocumentWorkspace::class, ['conversationId' => $otherConversation->id])->call('openDocument', $document->id)->assertNotFound();
        $staleDraft = $this->workspace()->call('openDocument', $document->id);
        $this->actingAs($outsider);

        $this->workspace()->assertNotFound();
        $staleDraft->call('deleteDocument')->assertNotFound();

        $this->assertModelExists($document);
    }

    public function test_guests_cannot_mount_or_save_a_stale_editor(): void
    {
        $workspace = $this->workspace()->call('newDocument')->set('title', 'Guest draft');
        auth()->logout();

        $this->workspace()->assertUnauthorized();
        $workspace->call('saveDocument')->assertUnauthorized();

        $this->assertDatabaseCount('documents', 0);
    }

    public function test_titles_categories_tags_and_block_text_are_escaped_in_the_list_and_preview(): void
    {
        $unsafe = '<script>alert(1)</script>';
        $workspace = $this->workspace()->call('newDocument')->set('title', $unsafe)->set('category', $unsafe)
            ->set('tagsInput', $unsafe)->set('blocks', [$this->block('paragraph', $unsafe)])
            ->call('saveDocument')->assertHasNoErrors()->call('togglePreview');

        $workspace->assertSeeHtml('&lt;script&gt;alert(1)&lt;/script&gt;')->assertDontSeeHtml('<script>alert(1)</script>');
    }

    #[TestWith(['title', '', 'title'])]
    #[TestWith(['title', '   ', 'title'])]
    #[TestWith(['visibility', 'public', 'visibility'])]
    #[TestWith(['blocks', [], 'blocks'])]
    #[TestWith(['blocks.0.type', 'html', 'blocks.0.type'])]
    #[TestWith(['blocks.0.extra', 'unexpected', 'blocks.0'])]
    #[TestWith(['blocks.0.checked', 'yes', 'blocks.0.checked'])]
    #[TestWith(['tagsInput', 'one,two,three,four,five,six,seven,eight,nine,ten,eleven', 'tagsInput'])]
    #[TestWith(['tagsInput', 'this-tag-is-longer-than-forty-characters-in-total', 'tagsInput'])]
    public function test_invalid_document_fields_are_rejected_without_persisting(string $property, mixed $value, string $error): void
    {
        $this->workspace()->call('newDocument')->set('title', 'Valid title')->set($property, $value)
            ->call('saveDocument')->assertHasErrors($error);

        $this->assertDatabaseCount('documents', 0);
    }

    public function test_invalid_and_excessive_blocks_are_rejected_without_losing_the_draft(): void
    {
        $workspace = $this->workspace()->call('newDocument')->set('title', 'Draft');
        $workspace->call('addBlock', 'html')->assertStatus(422);
        $workspace = $this->workspace()->call('newDocument')->set('title', 'Draft')
            ->set('blocks', array_fill(0, 100, $this->block('paragraph', 'Same block')))
            ->call('addBlock', 'paragraph')->assertHasErrors('blocks')->assertSet('title', 'Draft');
        $workspace->call('saveDocument')->assertHasErrors('blocks.0.id');

        $this->assertDatabaseCount('documents', 0);
    }

    public function test_removing_the_last_block_keeps_a_writable_empty_block(): void
    {
        $workspace = $this->workspace()->call('newDocument')->set('title', 'Blank page')->call('removeBlock', 0)
            ->assertSet('blocks.0.text', '')->call('saveDocument')->assertHasNoErrors();

        $this->assertCount(1, Document::sole()->blocks);
        $workspace->call('openDocument', Document::sole()->id)->call('deleteDocument')->assertHasNoErrors()->assertSee('Document deleted.');
        $this->assertDatabaseCount('documents', 0);
    }
}
