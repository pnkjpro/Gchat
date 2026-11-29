<section class="document-workspace" aria-label="Documents" wire:poll.5s
    x-data="{ dirty: false }"
    x-on:input="if ($event.target.closest('[data-document-editor]')) dirty = true"
    x-on:change="if ($event.target.closest('[data-document-editor]')) dirty = true"
    x-on:document-saved="dirty = false"
    x-on:document-editor-reset="dirty = false"
    x-on:beforeunload.window="if (dirty) { $event.preventDefault(); $event.returnValue = '' }">
    <aside class="document-library">
        <div class="document-library-heading"><div><span class="eyebrow">ROOM FOR AN IDEA</span><h3>Documents</h3></div><button type="button" class="button primary" x-on:click="if (!dirty || confirm('Discard unsaved document changes?')) { dirty = false; $wire.newDocument() }">+ New</button></div>
        <label for="document-search" class="sr-only">Search documents</label>
        <input id="document-search" type="search" wire:model.live.debounce.300ms="search" placeholder="Search titles and content" maxlength="200">
        <div class="document-filters">
            <label>Visibility<select wire:model.live="visibilityFilter"><option value="">All documents</option><option value="personal">Personal</option><option value="private">Private</option></select></label>
            <label>Category<select wire:model.live="categoryFilter"><option value="">All categories</option>@foreach($categories as $item)<option value="{{ $item }}">{{ $item }}</option>@endforeach</select></label>
            <label>Tag<select wire:model.live="tagFilter"><option value="">All tags</option>@foreach($tags as $item)<option value="{{ $item }}">#{{ $item }}</option>@endforeach</select></label>
        </div>
        <div class="document-list" aria-label="Saved documents" aria-live="polite">
            @forelse ($documents as $item)
                <button type="button" class="document-list-item {{ $documentId === $item->id ? 'selected' : '' }}" wire:key="document-{{ $item->id }}"
                    x-on:click="if (!dirty || confirm('Discard unsaved document changes?')) { dirty = false; $wire.openDocument({{ $item->id }}) }" @if($documentId === $item->id) aria-current="true" @endif>
                    <span class="document-list-meta">{{ ucfirst($item->visibility) }} @if($item->category) &middot; {{ $item->category }} @endif</span>
                    <strong>{{ $item->title }}</strong>
                    <span class="document-tag-list">@foreach($item->tags as $tag)<span>#{{ $tag }}</span>@endforeach</span>
                    <small>{{ $item->user->name }} &middot; {{ $item->updated_at->format('M j, H:i') }}</small>
                </button>
            @empty
                <div class="document-list-empty">No documents here yet. Start a new page or adjust your filters.</div>
            @endforelse
        </div>
        @if($documents->hasPages())
            <nav class="history-pagination" aria-label="Document pages"><button type="button" class="text-button" wire:click="previousPage('documentsPage')" @disabled($documents->onFirstPage())>Previous</button><span>{{ $documents->currentPage() }} / {{ $documents->lastPage() }}</span><button type="button" class="text-button" wire:click="nextPage('documentsPage')" @disabled(! $documents->hasMorePages())>Next</button></nav>
        @endif
    </aside>
    <div class="document-canvas">
        @if ($notice)<p class="document-notice" role="status">{{ $notice }}</p>@endif
        @if ($editing)
            <form wire:submit="saveDocument" data-document-editor wire:key="editor-{{ $documentId ?? 'new' }}" x-on:keydown.ctrl.s.prevent="$wire.saveDocument()" x-on:keydown.meta.s.prevent="$wire.saveDocument()">
                <div class="document-editor-toolbar">
                    <span class="document-save-hint" x-show="dirty" x-cloak>Unsaved changes</span>
                    <span class="document-save-hint" x-show="!dirty">{{ $documentId ? 'Saved page' : 'New page' }}</span>
                    <button type="button" class="text-button" wire:click="togglePreview">{{ $preview ? 'Edit' : 'Preview' }}</button>
                    <button type="button" class="text-button" x-on:click="if (!dirty || confirm('Discard unsaved document changes?')) { dirty = false; $wire.closeDocument() }">Close</button>
                    <button type="submit" class="button primary" wire:loading.attr="disabled" wire:target="saveDocument"><span wire:loading.remove wire:target="saveDocument">Save</span><span wire:loading wire:target="saveDocument">Saving...</span></button>
                </div>
                @if ($errors->any())
                    <div class="document-errors" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
                        @error('document')<button type="button" class="text-button" wire:click="openDocument({{ $documentId }})" wire:confirm="Reload the saved document and discard your unsaved edits?">Reload latest version</button>@enderror
                    </div>
                @endif
                <label for="document-title" class="sr-only">Document title</label>
                <input id="document-title" class="document-title" wire:model="title" placeholder="Untitled document" maxlength="200" required>
                <div class="document-properties">
                    <label>Visibility<select wire:model.live="visibility" @disabled(! $ownsDocument)><option value="personal">Personal - only you</option><option value="private">Private - shared in this chat</option></select></label>
                    <label>Category<input wire:model="category" maxlength="60" placeholder="e.g. Plans" list="document-categories"></label>
                    <label class="document-tags-input">Tags<input wire:model="tagsInput" maxlength="500" placeholder="e.g. travel, ideas, weekend"><small>Separate tags with commas. Up to 10 tags.</small></label>
                </div>
                <datalist id="document-categories">@foreach($categories as $item)<option value="{{ $item }}"></option>@endforeach</datalist>
                <p class="document-editor-help">{{ $visibility === 'personal' ? 'Only you can see and edit this page.' : 'Both people in this chat can edit this page. Only its creator can change visibility or delete it.' }} Save to keep your changes.</p>
                @if ($hasNewerVersion)
                    <div class="document-errors" role="status">A newer version is available. Copy any unsaved edits before reloading.
                        <button type="button" class="text-button" wire:click="openDocument({{ $documentId }})" wire:confirm="Reload the saved document and discard your unsaved edits?">Reload latest version</button>
                    </div>
                @endif
                @if ($preview)
                    <div class="document-preview">
                        @foreach($blocks as $block)
                            @switch($block['type'])
                                @case('heading')<h2>{{ $block['text'] }}</h2>@break
                                @case('bullets')<ul>@foreach(explode("\n", $block['text']) as $line)<li>{{ $line }}</li>@endforeach</ul>@break
                                @case('numbered')<ol>@foreach(explode("\n", $block['text']) as $line)<li>{{ $line }}</li>@endforeach</ol>@break
                                @case('checklist')<p class="document-check-preview {{ $block['checked'] ? 'complete' : '' }}"><span aria-hidden="true">{{ $block['checked'] ? '☑' : '☐' }}</span> {{ $block['text'] }}</p>@break
                                @case('quote')<blockquote>{{ $block['text'] }}</blockquote>@break
                                @case('code')<pre><code>{{ $block['text'] }}</code></pre>@break
                                @default <p>{{ $block['text'] }}</p>
                            @endswitch
                        @endforeach
                    </div>
                @else
                    <div class="document-blocks">
                        @foreach ($blocks as $index => $block)
                            @if (is_array($block))
                            @php($type = is_string($block['type'] ?? null) && isset($blockTypes[$block['type']]) ? $block['type'] : 'paragraph')
                            <div class="document-block document-block-{{ $type }}" wire:key="block-{{ is_string($block['id'] ?? null) ? $block['id'] : $index }}">
                                <div class="document-block-tools"><label class="sr-only" for="block-type-{{ $index }}">Block {{ $loop->iteration }} type</label><select id="block-type-{{ $index }}" wire:model.live="blocks.{{ $index }}.type" aria-label="Block {{ $loop->iteration }} type">@foreach($blockTypes as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select><button type="button" wire:click="moveBlock({{ $index }}, -1)" x-on:click="dirty = true" aria-label="Move block {{ $loop->iteration }} up" @disabled($loop->first)>&uarr;</button><button type="button" wire:click="moveBlock({{ $index }}, 1)" x-on:click="dirty = true" aria-label="Move block {{ $loop->iteration }} down" @disabled($loop->last)>&darr;</button><button type="button" wire:click="removeBlock({{ $index }})" x-on:click="dirty = true" aria-label="Remove block {{ $loop->iteration }}">&times;</button></div>
                                <div class="document-block-content">
                                    @if($type === 'checklist')<input type="checkbox" wire:model="blocks.{{ $index }}.checked" aria-label="Complete block {{ $loop->iteration }}">@endif
                                    <label for="block-text-{{ $index }}" class="sr-only">Block {{ $loop->iteration }} content</label>
                                    <textarea id="block-text-{{ $index }}" wire:model="blocks.{{ $index }}.text" maxlength="12000" rows="{{ $type === 'heading' ? 1 : 3 }}" placeholder="{{ in_array($type, ['bullets', 'numbered'], true) ? 'One list item per line...' : 'Write something...' }}"></textarea>
                                </div>
                            </div>
                            @endif
                        @endforeach
                    </div>
                    <div class="document-add-block"><span>Add a block</span>@foreach($blockTypes as $value => $label)<button type="button" wire:click="addBlock('{{ $value }}')" x-on:click="dirty = true" wire:loading.attr="disabled">+ {{ $label }}</button>@endforeach</div>
                @endif
                @if ($documentId && $ownsDocument)<div class="document-delete"><button type="button" class="text-button" wire:click="deleteDocument" wire:confirm="Permanently delete this document? It will be removed for everyone who can see it." wire:loading.attr="disabled">Delete document</button></div>@endif
            </form>
        @else
            <div class="document-welcome"><span class="eyebrow">A PAGE OF YOUR OWN</span><h3>Give an idea a little space.</h3><p>Create a page, add a few blocks, and keep it organised with tags and a category. Choose Personal for yourself or Private to work on it together.</p><button type="button" class="button primary" wire:click="newDocument">Create a document</button></div>
        @endif
    </div>
</section>
