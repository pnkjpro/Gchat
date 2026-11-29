<?php

namespace Tests\Feature;

use App\Livewire\Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageTodo;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MessageActionsTest extends TestCase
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

    private function chat(): Testable
    {
        return Livewire::test(Chat::class)->call('selectConversation', $this->conversation->id);
    }

    private function message(array $attributes = []): Message
    {
        return $this->conversation->messages()->create(array_merge([
            'user_id' => $this->alice->id,
            'body' => 'Remember the tickets',
        ], $attributes));
    }

    public function test_delete_for_me_hides_received_content_in_all_views_and_denies_direct_file_access(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('attachments/tickets.txt', 'Tickets');
        $message = $this->message([
            'user_id' => $this->bob->id, 'attachment_path' => 'attachments/tickets.txt',
            'attachment_name' => 'tickets.txt', 'attachment_mime' => 'text/plain', 'attachment_size' => 7,
            'links' => ['https://example.com/tickets'], 'pinned_at' => now(),
        ]);
        $chat = $this->chat()->call('addTodo', $message->id, 'personal')->call('addTodo', $message->id, 'private');

        $chat->call('deleteMessage', $message->id, 'me')->assertHasNoErrors()->assertDontSee('Remember the tickets')
            ->call('revealHistory')->assertDontSee('Remember the tickets')
            ->call('selectLibraryTab', 'media')->assertDontSee('tickets.txt')
            ->call('selectLibraryTab', 'links')->assertDontSee('example.com/tickets')
            ->call('selectLibraryTab', 'pinned')->assertDontSee('Remember the tickets')
            ->call('selectLibraryTab', 'todos')->assertDontSee('Remember the tickets');

        $this->assertModelExists($message);
        $this->assertDatabaseHas('message_user_states', ['message_id' => $message->id, 'user_id' => $this->alice->id]);
        $this->assertDatabaseMissing('message_todos', ['message_id' => $message->id, 'visibility' => 'personal']);
        $this->get(route('attachments.show', $message))->assertNotFound();
        $this->get(route('attachments.show', [$message, 'preview' => 1]))->assertNotFound();
        Storage::disk('local')->assertExists($message->attachment_path);

        $this->actingAs($this->bob);
        $this->chat()->call('revealHistory')->call('selectLibraryTab', 'todos')->assertSee('Remember the tickets');
        $this->get(route('attachments.show', $message))->assertOk()->assertDownload('tickets.txt');
    }

    public function test_sender_delete_for_both_permanently_removes_file_message_and_all_linked_state(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('attachments/remove.txt', 'Delete this file');
        $message = $this->message(['attachment_path' => 'attachments/remove.txt', 'attachment_name' => 'remove.txt', 'attachment_mime' => 'text/plain']);
        $chat = $this->chat()->call('addTodo', $message->id, 'personal')->call('addTodo', $message->id, 'private');
        $this->actingAs($this->bob);
        $this->chat()->call('addTodo', $message->id, 'personal')->call('deleteMessage', $message->id, 'me');
        $this->actingAs($this->alice);

        $chat->call('deleteMessage', $message->id, 'both')->assertHasNoErrors()->assertDontSee('Remember the tickets');

        $this->assertModelMissing($message);
        $this->assertDatabaseCount('message_todos', 0);
        $this->assertDatabaseCount('message_user_states', 0);
        Storage::disk('local')->assertMissing('attachments/remove.txt');
        $this->actingAs($this->bob);
        $this->chat()->call('revealHistory')->assertDontSee('Remember the tickets');
        $this->get(route('attachments.show', $message))->assertNotFound();
    }

    public function test_file_is_purged_when_both_people_delete_their_own_copy(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('attachments/last.txt', 'Last copy');
        $message = $this->message(['attachment_path' => 'attachments/last.txt', 'attachment_mime' => 'text/plain']);
        $this->chat()->call('deleteMessage', $message->id, 'me')->assertHasNoErrors();
        Storage::disk('local')->assertExists('attachments/last.txt');
        $this->actingAs($this->bob);

        $this->chat()->call('deleteMessage', $message->id, 'me')->assertHasNoErrors();

        $this->assertModelMissing($message);
        Storage::disk('local')->assertMissing('attachments/last.txt');
    }

    public function test_receiver_cannot_delete_for_both(): void
    {
        $message = $this->message();
        $this->actingAs($this->bob);

        $this->chat()->assertDontSee('Delete for both')->call('deleteMessage', $message->id, 'both')->assertForbidden();

        $this->assertModelExists($message);
        $this->assertDatabaseCount('message_user_states', 0);
    }

    public function test_storage_failure_keeps_the_message_and_todo_for_retry(): void
    {
        $message = $this->message(['attachment_path' => 'attachments/locked.txt', 'attachment_mime' => 'text/plain']);
        $chat = $this->chat()->call('addTodo', $message->id, 'private');
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('delete')->once()->with('attachments/locked.txt')->andReturnFalse();
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);

        $chat->call('deleteMessage', $message->id, 'both')->assertHasErrors('messageAction')
            ->assertSee('The file could not be deleted. Please try again.');

        $this->assertModelExists($message);
        $this->assertDatabaseCount('message_todos', 1);
        $this->assertDatabaseCount('message_user_states', 0);
    }

    public function test_personal_todos_are_private_to_each_owner_and_cannot_be_changed_by_the_other_person(): void
    {
        $message = $this->message();
        $aliceChat = $this->chat()->call('addTodo', $message->id, 'personal')->call('addTodo', $message->id, 'personal');
        $todo = MessageTodo::sole();
        $aliceChat->call('revealHistory')->call('selectLibraryTab', 'todos')->assertSee('Remember the tickets')->assertSee('Personal to-do');
        $this->actingAs($this->bob);

        $this->chat()->call('revealHistory')->call('selectLibraryTab', 'todos')->assertDontSee('Remember the tickets');
        $this->chat()->call('toggleTodo', $todo->id)->assertNotFound();
        $this->chat()->call('removeTodo', $todo->id)->assertNotFound();

        $this->assertDatabaseHas('message_todos', ['id' => $todo->id, 'completed_at' => null]);
        $this->chat()->call('addTodo', $message->id, 'personal')->assertHasNoErrors();
        $this->assertDatabaseCount('message_todos', 2);

        $this->actingAs($this->alice);
        $aliceChat->call('toggleTodo', $todo->id)->assertSee('Completed');
        $this->assertNotNull($todo->fresh()->completed_at);
        $aliceChat->call('toggleTodo', $todo->id)->assertDontSee('Completed')
            ->call('removeTodo', $todo->id)->assertDontSee('Remember the tickets');
        $this->assertModelMissing($todo);
        $this->assertModelExists($message);
    }

    public function test_private_todo_is_shared_deduplicated_and_can_be_completed_and_removed_by_either_person(): void
    {
        $this->freezeTime();
        $message = $this->message();
        $aliceChat = $this->chat()->call('addTodo', $message->id, 'private');
        $todo = MessageTodo::sole();
        $this->actingAs($this->bob);
        $this->travel(6)->seconds();

        $bobChat = $this->chat()->call('revealHistory')->call('selectLibraryTab', 'todos')
            ->assertSee('Remember the tickets')->assertSee('Private to-do')
            ->call('addTodo', $message->id, 'private')->call('toggleTodo', $todo->id)->assertSee('Completed');

        $this->assertDatabaseCount('message_todos', 1);
        $this->assertNotNull($todo->fresh()->completed_at);
        $this->actingAs($this->alice);
        $aliceChat->call('revealHistory')->call('selectLibraryTab', 'todos')->assertSee('Completed');
        $this->actingAs($this->bob);
        $bobChat->call('removeTodo', $todo->id)->assertDontSee('Remember the tickets');
        $this->assertModelMissing($todo);
        $this->assertModelExists($message);
        $this->actingAs($this->alice);
        $aliceChat->call('$refresh')->assertDontSee('Remember the tickets');
    }

    public function test_an_attachment_only_message_can_be_a_todo_and_removing_todo_preserves_file(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('attachments/task.txt', 'Task file');
        $message = $this->message(['body' => '', 'attachment_path' => 'attachments/task.txt', 'attachment_name' => 'task.txt', 'attachment_mime' => 'text/plain']);
        $chat = $this->chat()->call('addTodo', $message->id, 'personal')->call('revealHistory')->call('selectLibraryTab', 'todos')->assertSee('task.txt');

        $chat->call('removeTodo', MessageTodo::sole()->id)->assertDontSee('task.txt');

        Storage::disk('local')->assertExists('attachments/task.txt');
        $this->assertModelExists($message);
    }

    #[TestWith(['deleteMessage', 'me'])]
    #[TestWith(['deleteMessage', 'both'])]
    #[TestWith(['addTodo', 'personal'])]
    #[TestWith(['addTodo', 'private'])]
    public function test_message_actions_reject_other_conversations_hidden_messages_and_outsiders(string $action, string $scope): void
    {
        $message = $this->message();
        $other = User::factory()->create();
        $otherConversation = Conversation::create(['participant_one_id' => $this->alice->id, 'participant_two_id' => $other->id]);
        $foreign = $otherConversation->messages()->create(['user_id' => $this->alice->id, 'body' => 'Other conversation']);
        $this->chat()->call($action, $foreign->id, $scope)->assertNotFound();
        $chat = $this->chat()->call('deleteMessage', $message->id, 'me');
        $chat->call($action, $message->id, $scope)->assertNotFound();
        $chat = $this->chat();
        $this->actingAs($other);
        $chat->call($action, $message->id, $scope)->assertNotFound();

        $this->assertModelExists($message);
        $this->assertModelExists($foreign);
        $this->assertDatabaseCount('message_todos', 0);
    }

    #[TestWith(['toggleTodo'])]
    #[TestWith(['removeTodo'])]
    public function test_todo_actions_reject_other_conversations_hidden_messages_and_outsiders(string $action): void
    {
        $message = $this->message();
        $chat = $this->chat()->call('addTodo', $message->id, 'private');
        $todo = MessageTodo::sole();
        $other = User::factory()->create();
        $otherConversation = Conversation::create(['participant_one_id' => $this->alice->id, 'participant_two_id' => $other->id]);
        Livewire::test(Chat::class)->call('selectConversation', $otherConversation->id)->call($action, $todo->id)->assertNotFound();
        $chat->call('deleteMessage', $message->id, 'me')->call($action, $todo->id)->assertNotFound();
        $chat = $this->chat();
        $this->actingAs($other);
        $chat->call($action, $todo->id)->assertNotFound();

        $this->assertDatabaseHas('message_todos', ['id' => $todo->id, 'completed_at' => null]);
    }

    #[TestWith(['deleteMessage'])]
    #[TestWith(['addTodo'])]
    public function test_invalid_action_scopes_are_rejected(string $action): void
    {
        $message = $this->message();

        $this->chat()->call($action, $message->id, 'everyone')->assertStatus(422);

        $this->assertModelExists($message);
        $this->assertDatabaseCount('message_user_states', 0);
        $this->assertDatabaseCount('message_todos', 0);
    }
}
