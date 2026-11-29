<?php

namespace App\Livewire;

use App\Models\Conversation;
use App\Models\Document;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

class DocumentWorkspace extends Component
{
    use WithPagination;

    #[Locked]
    public int $conversationId;

    #[Locked]
    public ?int $documentId = null;

    #[Locked]
    public ?int $loadedVersion = null;

    #[Locked]
    public bool $editing = false;

    #[Locked]
    public bool $ownsDocument = true;

    #[Locked]
    public bool $preview = false;

    #[Locked]
    public string $notice = '';

    public string $title = '';

    public string $visibility = 'personal';

    public string $category = '';

    public string $tagsInput = '';

    public array $blocks = [];

    public string $search = '';

    public string $categoryFilter = '';

    public string $tagFilter = '';

    public string $visibilityFilter = '';

    public function mount(int $conversationId): void
    {
        $this->conversationId = $conversationId;
        $this->activeConversation();
    }

    public function newDocument(): void
    {
        $this->activeConversation();
        $this->resetEditor();
        $this->editing = true;
        $this->blocks = [$this->emptyBlock('paragraph')];
    }

    public function openDocument(int $id): void
    {
        $document = $this->documents()->findOrFail($id);
        $this->resetEditor();
        $this->documentId = $document->id;
        $this->loadedVersion = $document->version;
        $this->ownsDocument = $document->user_id === Auth::id();
        $this->title = $document->title;
        $this->visibility = $document->visibility;
        $this->category = $document->category ?? '';
        $this->tagsInput = implode(', ', $document->tags);
        $this->blocks = $document->blocks;
        $this->editing = true;
    }

    public function closeDocument(): void
    {
        $this->activeConversation();
        $this->resetEditor();
    }

    public function addBlock(string $type): void
    {
        $this->authorizeEditor();
        abort_unless(in_array($type, Document::BLOCK_TYPES, true), 422);
        if (count($this->blocks) >= 100) {
            $this->addError('blocks', 'A document can have up to 100 blocks.');

            return;
        }
        $this->blocks[] = $this->emptyBlock($type);
        $this->preview = false;
    }

    public function moveBlock(int $index, int $direction): void
    {
        $this->authorizeEditor();
        abort_unless(in_array($direction, [-1, 1], true), 422);
        $target = $index + $direction;
        abort_unless(array_key_exists($index, $this->blocks) && array_key_exists($target, $this->blocks), 422);
        [$this->blocks[$index], $this->blocks[$target]] = [$this->blocks[$target], $this->blocks[$index]];
    }

    public function removeBlock(int $index): void
    {
        $this->authorizeEditor();
        abort_unless(array_key_exists($index, $this->blocks), 422);
        array_splice($this->blocks, $index, 1);
        if ($this->blocks === []) {
            $this->blocks = [$this->emptyBlock('paragraph')];
        }
    }

    public function togglePreview(): void
    {
        $this->authorizeEditor();
        $this->validateDraft();
        $this->preview = ! $this->preview;
    }

    public function saveDocument(): void
    {
        $this->authorizeEditor();
        $this->title = trim($this->title);
        $this->category = trim($this->category);
        $this->validateDraft();
        $tags = collect(explode(',', $this->tagsInput))
            ->map(fn (string $tag): string => Str::lower(trim($tag)))->filter(fn (string $tag): bool => $tag !== '')->unique()->values()->all();
        $this->validate(['tagsInput' => [function (string $attribute, mixed $value, \Closure $fail) use ($tags): void {
            if (count($tags) > 10 || collect($tags)->contains(fn (string $tag): bool => mb_strlen($tag) > 40)) {
                $fail('Use up to 10 tags, with no more than 40 characters each.');
            }
        }]]);

        $data = [
            'title' => $this->title,
            'visibility' => $this->visibility,
            'category' => $this->category !== '' ? $this->category : null,
            'tags' => $tags,
            'blocks' => array_values($this->blocks),
            'search_text' => Str::lower($this->title.' '.implode(' ', array_column($this->blocks, 'text'))),
        ];

        if ($this->documentId) {
            $document = $this->documents()->findOrFail($this->documentId);
            abort_if($document->user_id !== Auth::id() && $document->visibility !== $this->visibility, 403);
            $updated = $this->documents()->whereKey($document->id)->where('version', $this->loadedVersion)
                ->update(array_merge($data, ['tags' => json_encode($tags), 'blocks' => json_encode($data['blocks']), 'version' => $this->loadedVersion + 1]));
            if (! $updated) {
                $this->addError('document', 'This document changed since you opened it. Copy your edits before reloading the latest version.');

                return;
            }
            $this->loadedVersion++;
        } else {
            $document = new Document($data);
            $document->conversation_id = $this->conversationId;
            $document->user_id = Auth::id();
            $document->save();
            $this->documentId = $document->id;
            $this->loadedVersion = 1;
        }

        $this->tagsInput = implode(', ', $tags);
        $this->resetValidation();
        $this->notice = 'Document saved.';
        $this->dispatch('document-saved');
    }

    public function deleteDocument(): void
    {
        $document = $this->documents()->findOrFail($this->documentId);
        abort_unless($document->user_id === Auth::id(), 403);
        if (! $this->documents()->whereKey($document->id)->where('version', $this->loadedVersion)->delete()) {
            $this->addError('document', 'This document changed since you opened it. Reload the latest version before deleting.');

            return;
        }
        $this->resetEditor();
        $this->notice = 'Document deleted.';
        $this->resetPage(pageName: 'documentsPage');
    }

    public function updated(string $property): void
    {
        if ($property === 'blocks' || str_starts_with($property, 'blocks.')) {
            $this->preview = false;
        }
        if (in_array($property, ['search', 'categoryFilter', 'tagFilter', 'visibilityFilter'], true)) {
            $this->resetPage(pageName: 'documentsPage');
        } else {
            $this->notice = '';
        }
    }

    private function validateDraft(): void
    {
        $this->validate([
            'title' => ['required', 'string', 'max:200'],
            'visibility' => ['required', Rule::in(['personal', 'private'])],
            'category' => ['string', 'max:60'],
            'tagsInput' => ['string', 'max:500'],
            'blocks' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'blocks.*' => ['required', 'array:id,type,text,checked'],
            'blocks.*.id' => ['required', 'uuid', 'distinct'],
            'blocks.*.type' => ['required', Rule::in(Document::BLOCK_TYPES)],
            'blocks.*.text' => ['present', 'string', 'max:12000'],
            'blocks.*.checked' => ['required', 'boolean'],
        ]);
    }

    private function resetEditor(): void
    {
        $this->reset('documentId', 'loadedVersion', 'editing', 'ownsDocument', 'preview', 'notice', 'title', 'visibility', 'category', 'tagsInput', 'blocks');
        $this->resetValidation();
        $this->dispatch('document-editor-reset');
    }

    /** @return array{id: string, type: string, text: string, checked: bool} */
    private function emptyBlock(string $type): array
    {
        return ['id' => (string) Str::uuid(), 'type' => $type, 'text' => '', 'checked' => false];
    }

    private function authorizeEditor(): void
    {
        $this->activeConversation();
        abort_unless($this->editing, 422);
        if ($this->documentId) {
            $this->documents()->findOrFail($this->documentId);
        }
    }

    private function activeConversation(): Conversation
    {
        abort_unless(Auth::check(), 401);

        return Conversation::forUser(Auth::id())->findOrFail($this->conversationId);
    }

    private function documents(): Builder
    {
        $conversation = $this->activeConversation();

        return Document::where('conversation_id', $conversation->id)->visibleTo(Auth::id());
    }

    public function render(): View
    {
        $query = $this->documents();
        $metadata = (clone $query)->get(['category', 'tags']);
        if ($this->search !== '') {
            $query->where('search_text', 'like', '%'.Str::lower(trim(mb_substr($this->search, 0, 200))).'%');
        }
        if ($this->categoryFilter !== '') {
            $query->where('category', $this->categoryFilter);
        }
        if ($this->tagFilter !== '') {
            $query->whereJsonContains('tags', $this->tagFilter);
        }
        if ($this->visibilityFilter !== '') {
            $query->where('visibility', $this->visibilityFilter);
        }

        $currentDocument = $this->documentId ? $this->documents()->findOrFail($this->documentId) : null;

        return view('livewire.document-workspace', [
            'documents' => $query->select(['id', 'user_id', 'title', 'visibility', 'category', 'tags', 'updated_at'])
                ->with('user:id,name')->orderByDesc('updated_at')->orderByDesc('id')->paginate(12, pageName: 'documentsPage'),
            'categories' => $metadata->pluck('category')->filter(fn (?string $category): bool => $category !== null && $category !== '')->unique()->sort()->values(),
            'tags' => $metadata->pluck('tags')->flatten()->unique()->sort()->values(),
            'blockTypes' => ['paragraph' => 'Text', 'heading' => 'Heading', 'bullets' => 'Bullet list', 'numbered' => 'Numbered list', 'checklist' => 'To-do', 'quote' => 'Quote', 'code' => 'Code'],
            'hasNewerVersion' => $currentDocument && $currentDocument->version !== $this->loadedVersion,
        ]);
    }
}
