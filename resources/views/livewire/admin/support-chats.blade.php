<div>
    <x-admin.page-head :title="__('admin.support_chats.title')" :sub="trans_choice('admin.support_chats.count', $conversations->total(), ['count' => $conversations->total()])" />

    @if (session('status'))
        <p class="ad-flash" role="status">{{ session('status') }}</p>
    @endif

    <div class="ad-row" style="gap:16px;align-items:flex-start;flex-wrap:wrap">
        <div class="ad-stack" style="flex:1 1 260px;min-inline-size:0">
            @forelse ($conversations as $conversation)
                @php($unread = $conversation->staff_read_at === null || $conversation->staff_read_at->lt($conversation->last_message_at))
                <x-admin.card flush wire:key="chat-{{ $conversation->id }}">
                    <button type="button" class="ad-card__body ad-link" style="display:block;inline-size:100%;text-align:start" wire:click="open('{{ $conversation->id }}')">
                        <span style="font-weight:{{ $unread ? '700' : '400' }}"><bdi>{{ $conversation->user?->full_name ?? '—' }}</bdi></span>
                        @if ($unread)
                            <span class="ad-chip ad-chip--warn">{{ __('admin.support_chats.unread') }}</span>
                        @endif
                        <span class="ad-muted ad-num" style="display:block;font-size:12px">{{ $conversation->last_message_at?->timezone('Africa/Cairo')->format('j M H:i') }}</span>
                    </button>
                </x-admin.card>
            @empty
                <x-admin.card>
                    <p class="ad-muted">{{ __('admin.support_chats.empty') }}</p>
                </x-admin.card>
            @endforelse

            {{ $conversations->links() }}
        </div>

        <div style="flex:2 1 360px;min-inline-size:0">
            @if ($open)
                <x-admin.card>
                    <div style="font-weight:700;margin-block-end:8px"><bdi>{{ $open->user?->full_name ?? '—' }}</bdi></div>
                    <div class="ad-stack">
                        @foreach ($messages as $message)
                            <div wire:key="msg-{{ $message->id }}" style="align-self:{{ $message->author === 'staff' ? 'flex-end' : 'flex-start' }};max-inline-size:80%">
                                <div class="ad-muted" style="font-size:12px">
                                    {{ $message->author === 'staff' ? ($message->admin?->name ?? __('admin.support_chats.staff')) : __('admin.support_chats.member') }}
                                    · <span class="ad-num">{{ $message->created_at?->timezone('Africa/Cairo')->format('j M H:i') }}</span>
                                    @if ($message->context)
                                        · {{ $message->context }}
                                    @endif
                                </div>
                                @if ($message->body)
                                    <p style="white-space:pre-wrap">{{ $message->body }}</p>
                                @endif
                                @if ($message->image_path)
                                    <a class="ad-link" href="{{ route('admin.files.support-image', $message->id) }}" target="_blank" rel="noopener">{{ __('admin.support_chats.image') }}</a>
                                @endif
                            </div>
                        @endforeach
                    </div>

                    @if ($mayReply)
                        <form wire:submit="send" class="ad-stack" style="margin-block-start:12px">
                            <label class="ad-label" for="support-reply">{{ __('admin.support_chats.reply') }}</label>
                            <textarea id="support-reply" class="ad-input" rows="3" wire:model="reply" maxlength="2000"></textarea>
                            @error('reply') <p class="ad-error">{{ $message }}</p> @enderror
                            <button type="submit" class="ad-btn ad-btn--primary">{{ __('admin.support_chats.send') }}</button>
                        </form>
                    @endif
                </x-admin.card>
            @else
                <x-admin.card>
                    <p class="ad-muted">{{ __('admin.support_chats.pick') }}</p>
                </x-admin.card>
            @endif
        </div>
    </div>
</div>
