{{--
    SUPPORT CHAT. Conversations on one side, the open one on the other. Refreshes itself every
    5 seconds while the tab is visible, so a member's new message shows up without a reload.
--}}
<div wire:poll.5s.visible>
    <x-admin.page-head :title="__('admin/support_chat.title')" :sub="__('admin/support_chat.sub', ['opens' => $hours['opensAt'], 'closes' => $hours['closesAt']])">
        <span @class(['ad-chip', 'ad-chip--ok' => $hours['open'], 'ad-chip--warn' => ! $hours['open']])>
            {{ $hours['open'] ? __('admin/support_chat.now_open') : __('admin/support_chat.now_closed') }}
        </span>
    </x-admin.page-head>

    <div class="ad-sc">
        {{-- ───────── Conversations ───────── --}}
        <aside class="ad-sc__list">
            <div class="ad-sc__filters" role="tablist">
                @foreach (\App\Livewire\Admin\SupportChat::FILTERS as $name)
                    <button type="button" role="tab" wire:key="f-{{ $name }}" wire:click="$set('filter', '{{ $name }}')"
                            @class(['ad-sc__filter', 'is-active' => $activeFilter === $name]) aria-selected="{{ $activeFilter === $name ? 'true' : 'false' }}">
                        {{ __('admin/support_chat.filters.'.$name) }}
                        @if (isset($counts[$name]) && $counts[$name] > 0)
                            <span class="ad-sc__count">{{ $counts[$name] }}</span>
                        @endif
                    </button>
                @endforeach
            </div>
            <label class="ad-search" style="margin:8px">
                <x-admin.icon name="search" />
                <input type="search" wire:model.live.debounce.400ms="search" placeholder="{{ __('admin/support_chat.search') }}" aria-label="{{ __('admin/support_chat.search') }}">
            </label>

            <ul class="ad-sc__items">
                @forelse ($conversations as $conversation)
                    @php($last = $conversation->latestMessage)
                    <li wire:key="conv-{{ $conversation->id }}">
                        <button type="button" wire:click="select('{{ $conversation->id }}')"
                                @class(['ad-sc__item', 'is-active' => $current?->id === $conversation->id, 'is-unread' => $conversation->unread_count > 0])>
                            <span class="ad-avatar" aria-hidden="true">{{ mb_substr((string) $conversation->user?->full_name, 0, 1) }}</span>
                            <span class="ad-sc__item-body">
                                <span class="ad-sc__item-top">
                                    <strong><bdi>{{ $conversation->user?->full_name ?? '—' }}</bdi></strong>
                                    <span class="ad-muted ad-num">{{ $conversation->last_message_at?->diffForHumans(short: true) }}</span>
                                </span>
                                <span class="ad-sc__preview" dir="auto">
                                    @if ($last?->sender?->value === 'staff')<span class="ad-muted">{{ __('admin/support_chat.you') }}:</span>@endif
                                    {{ $last?->body === null && $last?->image_path !== null ? __('admin/support_chat.photo') : \Illuminate\Support\Str::limit((string) $last?->body, 70) }}
                                </span>
                                <span class="ad-sc__item-meta">
                                    @if ($conversation->unread_count > 0)
                                        <span class="ad-sc__count">{{ $conversation->unread_count }}</span>
                                    @endif
                                    @if ($conversation->assignee)
                                        <span class="ad-muted">· {{ $conversation->assignee->name }}</span>
                                    @endif
                                    @if ($conversation->status->value === 'closed')
                                        <span class="ad-chip ad-chip--plain">{{ __('admin/support_chat.closed') }}</span>
                                    @endif
                                </span>
                            </span>
                        </button>
                    </li>
                @empty
                    <li><x-admin.state kind="empty" :title="__('admin/support_chat.empty_'.$activeFilter)" /></li>
                @endforelse
            </ul>
            <div style="padding:0 8px 8px"><x-rq-pager :page="$conversations" /></div>
        </aside>

        {{-- ───────── The conversation ───────── --}}
        <section class="ad-sc__thread">
            @if ($current === null)
                <x-admin.state kind="empty" :title="__('admin/support_chat.pick')" />
            @else
                <header class="ad-sc__thread-head">
                    <span class="ad-avatar ad-drv__avatar" aria-hidden="true">{{ mb_substr((string) $current->user?->full_name, 0, 1) }}</span>
                    <div style="flex:1;min-inline-size:0">
                        <div class="ad-drv__name"><bdi>{{ $current->user?->full_name ?? '—' }}</bdi></div>
                        <div class="ad-muted" style="font-size:12.5px">
                            {{ $current->assignee ? __('admin/support_chat.handled_by', ['name' => $current->assignee->name]) : __('admin/support_chat.nobody') }}
                            @if ($current->status->value === 'closed') · {{ __('admin/support_chat.closed_at', ['when' => $current->closed_at?->diffForHumans() ?? '—']) }} @endif
                        </div>
                    </div>
                    <div class="ad-row" style="gap:6px">
                        @if ($mayOpenMember && $current->user)
                            <a class="ad-btn ad-btn--sm" href="{{ route('admin.members.show', $current->user_id) }}" wire:navigate>{{ __('admin/support_chat.profile') }}</a>
                        @endif
                        @if ($mayReply)
                            @if ($current->assigned_admin_id !== auth('admin')->id())
                                <button type="button" class="ad-btn ad-btn--sm" wire:click="takeIt">{{ __('admin/support_chat.take') }}</button>
                            @endif
                            @if ($current->status->value === 'open')
                                <button type="button" class="ad-btn ad-btn--sm ad-btn--quiet" wire:click="close" wire:confirm="{{ __('admin/support_chat.close_confirm') }}">{{ __('admin/support_chat.close') }}</button>
                            @endif
                        @endif
                    </div>
                </header>

                <div class="ad-sc__messages" id="sc-messages"
                     x-data x-init="$el.scrollTop = $el.scrollHeight" x-effect="$el.scrollTop = $el.scrollHeight">
                    @foreach ($messages as $message)
                        <div wire:key="m-{{ $message->id }}" @class(['ad-sc__msg', 'is-member' => $message->sender->value === 'member', 'is-staff' => $message->sender->value === 'staff', 'is-system' => $message->sender->value === 'system'])>
                            <div class="ad-sc__bubble" dir="auto">
                                {{ $message->body }}
                                @if ($message->image_path)
                                    <a class="ad-link" style="display:block" href="{{ route('admin.files.support-image', $message->id) }}" target="_blank" rel="noopener">{{ __('admin/support_chat.photo') }}</a>
                                @endif
                            </div>
                            <div class="ad-sc__msg-meta">
                                @if ($message->sender->value === 'staff') {{ $message->admin?->name }} · @endif
                                @if ($message->sender->value === 'system') {{ __('admin/support_chat.auto_reply') }} · @endif
                                <span class="ad-num">{{ $message->created_at->timezone('Africa/Cairo')->format('j M, H:i') }}</span>
                                @if ($message->context) · {{ __('admin/support_chat.about', ['context' => $message->context]) }} @endif
                                @if ($message->sender->value !== 'member' && $message->read_at) · {{ __('admin/support_chat.seen') }} @endif
                            </div>
                        </div>
                    @endforeach
                </div>

                @if ($mayReply)
                    <form wire:submit="send" class="ad-sc__compose">
                        @if ($canned->isNotEmpty())
                            <div class="ad-sc__canned">
                                @foreach ($canned as $item)
                                    <button type="button" class="ad-btn ad-btn--sm ad-btn--quiet" wire:key="cr-{{ $item->id }}" wire:click="useCanned('{{ $item->id }}')" title="{{ \Illuminate\Support\Str::limit($item->body, 120) }}">{{ $item->title }}</button>
                                @endforeach
                            </div>
                        @endif
                        <div class="ad-sc__compose-row">
                            <textarea class="ad-textarea" rows="2" dir="auto" wire:model="reply" placeholder="{{ __('admin/support_chat.reply_placeholder') }}"
                                      aria-label="{{ __('admin/support_chat.reply') }}"
                                      x-on:keydown.enter="if (! $event.shiftKey) { $event.preventDefault(); $wire.send() }"></textarea>
                            <button type="submit" class="ad-btn ad-btn--primary" wire:loading.attr="disabled" wire:target="send">{{ __('admin/support_chat.send') }}</button>
                        </div>
                        @error('reply') <span class="ad-error">{{ $message }}</span> @enderror
                        <span class="ad-hint">{{ $current->status->value === 'closed' ? __('admin/support_chat.reply_reopens') : __('admin/support_chat.enter_hint') }}</span>
                    </form>
                @else
                    <p class="ad-hint" style="padding:12px 16px;margin:0">{{ __('admin.queue.view_only') }}</p>
                @endif
            @endif
        </section>
    </div>

    {{-- ───────── Saved replies ───────── --}}
    @if ($mayReply)
        <x-admin.card :title="__('admin/support_chat.canned')" bar style="margin-block-start:16px">
            <x-slot:actions>
                <button type="button" class="ad-btn ad-btn--sm" wire:click="$toggle('managingCanned')">{{ $managingCanned ? __('admin.queue.cancel') : __('admin/support_chat.canned_manage') }}</button>
            </x-slot:actions>
            @if ($managingCanned)
                <form wire:submit="saveCanned" class="ad-sc__canned-form">
                    <input class="ad-input" type="text" maxlength="80" wire:model="cannedTitle" placeholder="{{ __('admin/support_chat.canned_title') }}" aria-label="{{ __('admin/support_chat.canned_title') }}">
                    <textarea class="ad-textarea" rows="2" dir="auto" wire:model="cannedBody" placeholder="{{ __('admin/support_chat.canned_body') }}" aria-label="{{ __('admin/support_chat.canned_body') }}"></textarea>
                    <button type="submit" class="ad-btn ad-btn--primary">{{ __('admin/support_chat.canned_add') }}</button>
                    @error('cannedTitle') <span class="ad-error">{{ $message }}</span> @enderror
                    @error('cannedBody') <span class="ad-error">{{ $message }}</span> @enderror
                </form>
            @endif
            @if ($canned->isEmpty())
                <p class="ad-hint" style="margin:0">{{ __('admin/support_chat.canned_none') }}</p>
            @else
                <ul class="ad-sc__canned-list">
                    @foreach ($canned as $item)
                        <li wire:key="crl-{{ $item->id }}">
                            <div><strong>{{ $item->title }}</strong><div class="ad-muted" dir="auto">{{ $item->body }}</div></div>
                            @if ($managingCanned)
                                <button type="button" class="ad-btn ad-btn--sm ad-btn--dangerline" wire:click="deleteCanned('{{ $item->id }}')" wire:confirm="{{ __('admin/support_chat.canned_delete_confirm') }}">{{ __('admin/support_chat.canned_delete') }}</button>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-admin.card>
    @endif
</div>
