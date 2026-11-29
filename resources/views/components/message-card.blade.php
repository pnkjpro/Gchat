@props(['message', 'mode', 'lifetime', 'tab' => 'history'])
@php($own = $message->user_id === auth()->id())
@php($remainingMs = max(0, $message->created_at->copy()->addSeconds($lifetime)->getTimestampMs() - now()->getTimestampMs()))
<article class="message {{ $own ? 'own' : '' }} {{ $tab === 'media' ? 'media-message' : '' }}" wire:key="message-{{ $message->id }}-{{ $mode }}-{{ $tab }}"
    @if ($mode === 'm1') x-data="{ visible: true, timer: null, destroy() { clearTimeout(this.timer) } }" x-init="timer = setTimeout(() => visible = false, {{ $remainingMs }})" x-show="visible" @endif>
    <div class="message-top"><span class="message-author">{{ $own ? 'You' : $message->user->name }}</span>@if($mode === 'm2')<button type="button" class="pin-button {{ $message->pinned_at ? 'is-pinned' : '' }}" wire:click="togglePin({{ $message->id }})" aria-label="{{ $message->pinned_at ? 'Unpin' : 'Pin' }} message {{ $message->id }}">{{ $message->pinned_at ? '◆ Pinned' : '◇ Pin' }}</button>@endif</div>
    <details class="message-actions" x-on:click="if ($event.target.closest('button')) $el.open = false">
        <summary aria-label="Actions for message {{ $message->id }}">Actions <span aria-hidden="true">&#8943;</span></summary>
        <div class="message-action-menu">
            <span class="action-menu-label">ADD TO TO-DO</span>
            <button type="button" wire:click="addTodo({{ $message->id }}, 'personal')" wire:loading.attr="disabled" @disabled($message->todos->contains('visibility', 'personal'))>Personal <small>Only you</small></button>
            <button type="button" wire:click="addTodo({{ $message->id }}, 'private')" wire:loading.attr="disabled" @disabled($message->todos->contains('visibility', 'private'))>Private <small>Shared in this chat</small></button>
            <span class="action-menu-label">DELETE MESSAGE</span>
            <button type="button" wire:click="deleteMessage({{ $message->id }}, 'me')" wire:confirm="Delete this message for you? It will disappear from your views and to-dos. The other person keeps their copy." wire:loading.attr="disabled">Delete for me</button>
            @if ($own)
                <button type="button" class="delete-both" wire:click="deleteMessage({{ $message->id }}, 'both')" wire:confirm="Permanently delete this message for both people? Any attached file and linked to-dos will also be permanently deleted." wire:loading.attr="disabled">Delete for both</button>
            @endif
        </div>
    </details>
    @if ($message->body !== '' && $tab !== 'media')
        <div class="message-bubble">{{ $message->body }}</div>
    @endif
    @if ($message->attachment_path)
        <div class="attachment-card">
            @if ($message->isImage())
                <a href="{{ route('attachments.show', $message) }}" target="_blank" rel="noopener"><img src="{{ route('attachments.show', [$message, 'preview' => 1]) }}" alt="{{ $message->attachment_name }}" loading="lazy" class="attachment-image"></a>
            @elseif (in_array($message->attachment_mime, ['video/mp4', 'video/webm'], true))
                <video controls preload="none" src="{{ route('attachments.show', [$message, 'preview' => 1]) }}"></video>
            @elseif (str_starts_with($message->attachment_mime, 'audio/'))
                <audio controls preload="none" src="{{ route('attachments.show', [$message, 'preview' => 1]) }}"></audio>
            @endif
            <a class="file-download" href="{{ route('attachments.show', $message) }}"><span class="file-symbol" aria-hidden="true">↧</span><span><strong>{{ $message->attachment_name }}</strong><small>{{ number_format($message->attachment_size / 1024, 1) }} KB · Download</small></span></a>
        </div>
    @endif
    @if ($mode === 'm2' && $message->links && $tab !== 'media')
        <div class="message-links">@foreach($message->links as $url)<a href="{{ $url }}" target="_blank" rel="noopener noreferrer nofollow"><span aria-hidden="true">↗</span><span><strong>{{ parse_url($url, PHP_URL_HOST) }}</strong><small>{{ $url }}</small></span></a>@endforeach</div>
    @endif
    @if ($mode === 'm2' && $message->todos->isNotEmpty())
        <div class="message-todos">
            @foreach ($message->todos as $todo)
                <div class="todo-item {{ $todo->completed_at ? 'is-complete' : '' }}" wire:key="todo-{{ $todo->id }}">
                    <button type="button" class="todo-toggle" wire:click="toggleTodo({{ $todo->id }})" wire:loading.attr="disabled" aria-pressed="{{ $todo->completed_at ? 'true' : 'false' }}" aria-label="{{ $todo->completed_at ? 'Reopen' : 'Complete' }} {{ $todo->visibility }} to-do for message {{ $message->id }}"><span aria-hidden="true">{{ $todo->completed_at ? '☑' : '☐' }}</span> {{ ucfirst($todo->visibility) }} to-do <small>{{ $todo->completed_at ? 'Completed' : 'To do' }}</small></button>
                    <button type="button" class="todo-remove" wire:click="removeTodo({{ $todo->id }})" wire:loading.attr="disabled" aria-label="Remove {{ $todo->visibility }} to-do for message {{ $message->id }}">Remove</button>
                </div>
            @endforeach
        </div>
    @endif
    <span class="message-time">{{ $message->created_at->format('H:i') }}@if($mode === 'm1') · ◷@else · {{ $message->created_at->format('M j, Y') }}@endif</span>
</article>
