{{--
    CAMPAIGNS. The list (what each sends, to whom, when, how many reached and read it), and a
    composer that opens on "New campaign": the kind as three cards, then when, who, why, what.
--}}
<div>
    <x-admin.page-head :title="__('admin/campaigns.title')" :sub="__('admin/campaigns.sub')">
        @unless ($composing)
            <button type="button" class="ad-btn ad-btn--primary" wire:click="$set('composing', true)">{{ __('admin/campaigns.new') }}</button>
        @endunless
    </x-admin.page-head>

    @if ($composing)
        <form wire:submit="save" class="ad-cmp-form">
            {{-- 1 · What kind --}}
            <div class="ad-cmp-kinds" role="radiogroup" aria-label="{{ __('admin/campaigns.kind') }}">
                @foreach (['once' => 'calendar', 'recurring' => 'swap', 'trigger' => 'target'] as $value => $icon)
                    <label @class(['ad-cmp-kind', 'is-on' => $kind === $value]) wire:key="kind-{{ $value }}">
                        <input type="radio" class="ad-sr" value="{{ $value }}" wire:model.live="kind">
                        <x-admin.icon :name="$icon" size="20" />
                        <strong>{{ __('admin/campaigns.kinds.'.$value) }}</strong>
                        <span class="ad-hint">{{ __('admin/campaigns.kinds_hint.'.$value) }}</span>
                    </label>
                @endforeach
            </div>

            <div class="ad-cmp-grid">
                {{-- 2 · When --}}
                <section class="ad-cmp-box">
                    <h3 class="ad-drv__panel-title"><x-admin.icon name="calendar" size="15" />{{ __('admin/campaigns.when') }}</h3>
                    @if ($kind === 'once')
                        <div class="ad-field">
                            <label class="ad-label" for="cmp-at">{{ __('admin/campaigns.schedule_at') }}</label>
                            <input id="cmp-at" type="datetime-local" class="ad-input" wire:model="scheduleAt">
                            <span class="ad-hint">{{ __('admin/campaigns.schedule_hint') }}</span>
                            @error('scheduleAt') <span class="ad-error">{{ $message }}</span> @enderror
                        </div>
                    @elseif ($kind === 'recurring')
                        <div class="ad-field">
                            <span class="ad-label">{{ __('admin/campaigns.days') }}</span>
                            <div class="ad-cmp-days">
                                @foreach ($weekdays as $i => $day)
                                    <label @class(['ad-cmp-day', 'is-on' => in_array((string) $i, array_map('strval', $days), true)]) wire:key="d-{{ $i }}">
                                        <input type="checkbox" class="ad-sr" value="{{ $i }}" wire:model.live="days">
                                        {{ __('admin/campaigns.weekdays.'.$day) }}
                                    </label>
                                @endforeach
                            </div>
                            @error('days') <span class="ad-error">{{ $message }}</span> @enderror
                        </div>
                        <div class="ad-field">
                            <label class="ad-label" for="cmp-time">{{ __('admin/campaigns.send_time') }}</label>
                            <input id="cmp-time" type="time" class="ad-input" style="max-inline-size:160px" wire:model="sendTime">
                            @error('sendTime') <span class="ad-error">{{ $message }}</span> @enderror
                        </div>
                        <p class="ad-hint" style="margin:0">{{ __('admin/campaigns.quiet_hours') }}</p>
                    @else
                        <div class="ad-field">
                            <label class="ad-label" for="cmp-trigger">{{ __('admin/campaigns.trigger') }}</label>
                            <select id="cmp-trigger" class="ad-select" wire:model.live="trigger">
                                @foreach (\App\Domains\Campaign\Enums\CampaignTrigger::cases() as $case)
                                    <option value="{{ $case->value }}">{{ __('admin/campaigns.triggers.'.$case->value) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="ad-field">
                            <label class="ad-label" for="cmp-days">{{ __('admin/campaigns.trigger_days') }}</label>
                            <input id="cmp-days" type="number" min="1" max="365" class="ad-input ad-num" style="max-inline-size:120px" wire:model.live.debounce.400ms="triggerDays">
                            @error('triggerDays') <span class="ad-error">{{ $message }}</span> @enderror
                        </div>
                        <p class="ad-hint" style="margin:0">{{ __('admin/campaigns.trigger_hint') }} {{ __('admin/campaigns.quiet_hours') }}</p>
                    @endif
                </section>

                {{-- 3 · Who, and which switch it obeys --}}
                <section class="ad-cmp-box">
                    <h3 class="ad-drv__panel-title"><x-admin.icon name="users" size="15" />{{ __('admin/campaigns.who') }}</h3>
                    <div class="ad-field">
                        <label class="ad-label" for="cmp-aud">{{ __('admin/campaigns.audience') }}</label>
                        <select id="cmp-aud" class="ad-select" wire:model.live="audience">
                            @foreach (['everyone', 'passengers', 'drivers'] as $value)
                                <option value="{{ $value }}">{{ __('admin/communication.audiences.'.$value) }}</option>
                            @endforeach
                        </select>
                    </div>
                    @foreach (['service', 'marketing'] as $value)
                        <label @class(['ad-appv__switch', 'is-on' => $purpose === $value]) wire:key="p-{{ $value }}">
                            <input type="radio" value="{{ $value }}" wire:model.live="purpose">
                            <span><strong>{{ __('admin/campaigns.purposes.'.$value) }}</strong><span class="ad-hint">{{ __('admin/campaigns.purposes_hint.'.$value) }}</span></span>
                        </label>
                    @endforeach
                    @if ($estimate !== null)
                        <p class="ad-cmp-estimate"><x-admin.icon name="users" size="15" />{{ trans_choice('admin/campaigns.estimate', $estimate, ['count' => number_format($estimate)]) }}</p>
                    @endif
                </section>
            </div>

            {{-- 4 · What it says --}}
            <section class="ad-cmp-box">
                <h3 class="ad-drv__panel-title"><x-admin.icon name="megaphone" size="15" />{{ __('admin/campaigns.what') }}</h3>
                <div class="ad-field">
                    <label class="ad-label" for="cmp-name">{{ __('admin/campaigns.name') }}</label>
                    <input id="cmp-name" class="ad-input" maxlength="120" wire:model="name" placeholder="{{ __('admin/campaigns.name_placeholder') }}">
                    @error('name') <span class="ad-error">{{ $message }}</span> @enderror
                </div>
                <div class="ad-appv__pair">
                    <div class="ad-field">
                        <label class="ad-label" for="cmp-tar">{{ __('admin/communication.title_ar') }}</label>
                        <input id="cmp-tar" class="ad-input" dir="rtl" maxlength="120" wire:model="titleAr">
                        @error('titleAr') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="cmp-ten">{{ __('admin/communication.title_en') }}</label>
                        <input id="cmp-ten" class="ad-input" dir="ltr" maxlength="120" wire:model="titleEn">
                        @error('titleEn') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="cmp-bar">{{ __('admin/campaigns.body_ar') }}</label>
                        <textarea id="cmp-bar" class="ad-textarea" rows="3" dir="rtl" maxlength="1000" wire:model="bodyAr"></textarea>
                        @error('bodyAr') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="cmp-ben">{{ __('admin/campaigns.body_en') }}</label>
                        <textarea id="cmp-ben" class="ad-textarea" rows="3" dir="ltr" maxlength="1000" wire:model="bodyEn"></textarea>
                        @error('bodyEn') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                </div>
                <div class="ad-appv__pair">
                    <div class="ad-field">
                        <label class="ad-label" for="cmp-link">{{ __('admin/campaigns.link') }}</label>
                        <select id="cmp-link" class="ad-select" wire:model="link">
                            <option value="">{{ __('admin/campaigns.no_link') }}</option>
                            @foreach ($links as $value)
                                <option value="{{ $value }}">{{ __('admin/communication.links.'.$value) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <label @class(['ad-appv__switch', 'is-on' => $push]) style="align-self:end">
                        <input type="checkbox" wire:model.live="push">
                        <span><strong>{{ __('admin/campaigns.push') }}</strong><span class="ad-hint">{{ __('admin/campaigns.push_hint') }}</span></span>
                    </label>
                </div>
            </section>

            <div class="ad-row">
                <button type="submit" class="ad-btn ad-btn--primary" wire:loading.attr="disabled" wire:confirm="{{ __('admin/campaigns.confirm') }}">{{ __('admin/campaigns.save') }}</button>
                <button type="button" class="ad-btn" wire:click="cancel">{{ __('admin.queue.cancel') }}</button>
            </div>
        </form>
    @endif

    {{-- ───────── The campaigns ───────── --}}
    @if ($campaigns->isEmpty())
        <x-admin.card flush><x-admin.state kind="empty" :title="__('admin/campaigns.empty')" /></x-admin.card>
    @else
        <div class="ad-cmp-list">
            @foreach ($campaigns as $campaign)
                @php($status = $campaign->finished_at ? 'finished' : ($campaign->active ? ($campaign->kind->value === 'once' && $campaign->scheduled_for?->isFuture() ? 'scheduled' : 'active') : 'paused'))
                @php($readRate = $campaign->sent_count > 0 ? (int) round($campaign->read_count / $campaign->sent_count * 100) : null)
                <article class="ad-cmp-item" wire:key="cmp-{{ $campaign->id }}">
                    <div class="ad-cmp-item__main">
                        <div class="ad-cmp-item__title">
                            <strong>{{ $campaign->name }}</strong>
                            <span @class(['ad-chip', 'ad-chip--ok' => $status === 'active', 'ad-chip--info' => $status === 'scheduled', 'ad-chip--warn' => $status === 'paused', 'ad-chip--plain' => $status === 'finished'])>{{ __('admin/campaigns.status.'.$status) }}</span>
                            <span @class(['ad-chip', 'ad-chip--brand' => $campaign->purpose->value === 'service', 'ad-chip--plain' => $campaign->purpose->value === 'marketing'])>{{ __('admin/campaigns.purposes.'.$campaign->purpose->value) }}</span>
                        </div>
                        <div class="ad-cmp-item__meta">
                            <span>{{ __('admin/campaigns.kinds.'.$campaign->kind->value) }}:
                                @if ($campaign->kind->value === 'once')
                                    {{ $campaign->scheduled_for?->timezone('Africa/Cairo')->format('j M Y, H:i') }}
                                @elseif ($campaign->kind->value === 'recurring')
                                    {{ collect($weekdays)->filter(fn ($d, $i) => $campaign->runsOn($i))->map(fn ($d) => __('admin/campaigns.weekdays.'.$d))->implode('، ') }} · {{ $campaign->send_time }}
                                @else
                                    {{ trans_choice('admin/campaigns.trigger_summary.'.$campaign->trigger?->value, $campaign->trigger_days, ['days' => $campaign->trigger_days]) }}
                                @endif
                            </span>
                            <span aria-hidden="true">·</span>
                            <span>{{ __('admin/communication.audiences.'.$campaign->audience->value) }}</span>
                            @unless ($campaign->push)<span aria-hidden="true">·</span><span>{{ __('admin/campaigns.inbox_only') }}</span>@endunless
                        </div>
                        <div class="ad-cmp-item__text" dir="auto">{{ app()->getLocale() === 'ar' ? $campaign->title_ar : $campaign->title_en }} — <span class="ad-muted">{{ \Illuminate\Support\Str::limit(app()->getLocale() === 'ar' ? $campaign->body_ar : $campaign->body_en, 120) }}</span></div>
                    </div>
                    <div class="ad-cmp-item__stats">
                        <div><span class="ad-appv__num ad-num">{{ number_format($campaign->sent_count) }}</span><span class="ad-hint">{{ __('admin/campaigns.sent') }}</span></div>
                        <div><span class="ad-appv__num ad-num">{{ $readRate === null ? '—' : $readRate.'%' }}</span><span class="ad-hint">{{ __('admin/campaigns.read') }}</span></div>
                    </div>
                    <div class="ad-cmp-item__actions">
                        @if ($status !== 'finished')
                            <button type="button" class="ad-btn ad-btn--sm" wire:click="toggle('{{ $campaign->id }}')">{{ $campaign->active ? __('admin/campaigns.pause') : __('admin/campaigns.resume') }}</button>
                        @endif
                        @if ($campaign->sent_count === 0)
                            <button type="button" class="ad-btn ad-btn--sm ad-btn--dangerline" wire:click="delete('{{ $campaign->id }}')" wire:confirm="{{ __('admin/campaigns.delete_confirm') }}">{{ __('admin/campaigns.delete') }}</button>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>
    @endif
</div>
