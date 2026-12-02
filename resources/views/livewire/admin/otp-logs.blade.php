{{--
    OTP LOGS. Totals for the chosen period, then each code: when, the masked number, why it was
    asked for, what became of it. A full number in the search box shows only that number.
--}}
<div wire:poll.30s.visible>
    <x-admin.page-head :title="__('admin/otp_logs.title')" :sub="__('admin/otp_logs.sub', ['driver' => $driver])" />

    <div class="ad-toolbar">
        <div class="ad-sc__filters" role="tablist" style="border:1px solid var(--border-default);border-radius:var(--radius-md);padding:3px">
            @foreach (array_keys(\App\Livewire\Admin\OtpLogs::RANGES) as $name)
                <button type="button" role="tab" wire:key="r-{{ $name }}" wire:click="$set('range', '{{ $name }}')"
                        @class(['ad-sc__filter', 'is-active' => $range === $name]) aria-selected="{{ $range === $name ? 'true' : 'false' }}">{{ __('admin/otp_logs.ranges.'.$name) }}</button>
            @endforeach
        </div>
        <select class="ad-select" style="inline-size:auto" wire:model.live="status" aria-label="{{ __('admin/otp_logs.status') }}">
            <option value="">{{ __('admin/otp_logs.all_statuses') }}</option>
            @foreach (['verified', 'pending', 'expired', 'blocked'] as $value)
                <option value="{{ $value }}">{{ __('admin/otp_logs.statuses.'.$value) }}</option>
            @endforeach
        </select>
        <label class="ad-search" style="flex:1;min-inline-size:220px">
            <x-admin.icon name="search" />
            <input type="search" dir="ltr" wire:model.live.debounce.500ms="phone" placeholder="{{ __('admin/otp_logs.search') }}" aria-label="{{ __('admin/otp_logs.search') }}">
        </label>
    </div>

    <div class="ad-sys-grid">
        <div class="ad-sys-tile is-running"><span class="ad-sys-tile__dot" aria-hidden="true" style="background:var(--brand)"></span><div>
            <div class="ad-appv__num ad-num">{{ number_format($stats['total']) }}</div><div class="ad-sys-tile__state">{{ __('admin/otp_logs.cards.total') }}</div></div></div>
        <div class="ad-sys-tile is-running"><span class="ad-sys-tile__dot" aria-hidden="true"></span><div>
            <div class="ad-appv__num ad-num is-ok">{{ number_format($stats['verified']) }}@if ($stats['rate'] !== null)<span class="ad-muted" style="font-size:14px;font-weight:600"> · {{ $stats['rate'] }}%</span>@endif</div>
            <div class="ad-sys-tile__state">{{ __('admin/otp_logs.cards.verified') }}</div></div></div>
        <div class="ad-sys-tile is-starting"><span class="ad-sys-tile__dot" aria-hidden="true"></span><div>
            <div class="ad-appv__num ad-num is-warn">{{ number_format($stats['expired'] + $stats['pending']) }}</div><div class="ad-sys-tile__state">{{ __('admin/otp_logs.cards.unused') }}</div></div></div>
        <div @class(['ad-sys-tile', 'is-stopped' => $stats['blocked'] > 0, 'is-running' => $stats['blocked'] === 0])><span class="ad-sys-tile__dot" aria-hidden="true"></span><div>
            <div class="ad-appv__num ad-num">{{ number_format($stats['blocked']) }}</div><div class="ad-sys-tile__state">{{ __('admin/otp_logs.cards.blocked') }}</div></div></div>
        @if ($driver === 'akedly')
            <div @class(['ad-sys-tile', 'is-stopped' => $stats['unsent'] > 0, 'is-running' => $stats['unsent'] === 0])><span class="ad-sys-tile__dot" aria-hidden="true"></span><div>
                <div class="ad-appv__num ad-num">{{ number_format($stats['unsent']) }}</div><div class="ad-sys-tile__state">{{ __('admin/otp_logs.cards.unsent') }}</div></div></div>
        @endif
    </div>

    <x-admin.card flush>
        @if ($badPhone)
            <x-admin.state kind="empty" :title="__('admin/otp_logs.bad_phone')" />
        @elseif ($rows->isEmpty())
            <x-admin.state kind="empty" :title="$searching ? __('admin/otp_logs.none_for_phone') : __('admin/otp_logs.none')" />
        @else
            <div class="ad-table-wrap"><table class="ad-table ad-table--cards">
                <thead><tr>
                    <th>{{ __('admin/otp_logs.cols.when') }}</th>
                    <th>{{ __('admin/otp_logs.cols.phone') }}</th>
                    <th>{{ __('admin/otp_logs.cols.purpose') }}</th>
                    <th>{{ __('admin/otp_logs.cols.status') }}</th>
                    <th class="ad-end">{{ __('admin/otp_logs.cols.attempts') }}</th>
                    <th>{{ __('admin/otp_logs.cols.reference') }}</th>
                </tr></thead>
                <tbody>
                @foreach ($rows as $row)
                    @php($state = $row->status->value)
                    <tr wire:key="otp-{{ $row->id }}">
                        <td data-label="{{ __('admin/otp_logs.cols.when') }}" class="ad-num ad-muted" style="white-space:nowrap">{{ $row->created_at?->timezone('Africa/Cairo')->format('j M, H:i:s') }}</td>
                        <td data-label="{{ __('admin/otp_logs.cols.phone') }}" class="ad-mono" dir="ltr" style="text-align:start;white-space:nowrap">{{ \App\Livewire\Admin\OtpLogs::mask($row->phone_e164) }}</td>
                        <td data-label="{{ __('admin/otp_logs.cols.purpose') }}">{{ __('admin/otp_logs.purposes.'.$row->purpose->value) }}</td>
                        <td data-label="{{ __('admin/otp_logs.cols.status') }}">
                            <span class="ad-chip ad-chip--{{ ['verified' => 'ok', 'pending' => 'info', 'expired' => 'warn', 'blocked' => 'bad'][$state] ?? 'plain' }}">{{ __('admin/otp_logs.statuses.'.$state) }}</span>
                            @if ($row->verified_at)<span class="ad-hint ad-num" style="display:block">{{ __('admin/otp_logs.after', ['seconds' => max(0, $row->created_at->diffInSeconds($row->verified_at, true))]) }}</span>@endif
                        </td>
                        <td data-label="{{ __('admin/otp_logs.cols.attempts') }}" class="ad-end ad-num">{{ $row->attempt_count }}/{{ $row->max_attempts }}@if ($row->resend_count > 0)<span class="ad-hint" style="display:block">{{ trans_choice('admin/otp_logs.resends', $row->resend_count, ['count' => $row->resend_count]) }}</span>@endif</td>
                        <td data-label="{{ __('admin/otp_logs.cols.reference') }}">
                            @if ($row->provider_reference)
                                <span class="ad-code" dir="ltr" style="user-select:all">{{ $row->provider_reference }}</span>
                            @else
                                <span class="ad-muted">{{ $driver === 'akedly' ? __('admin/otp_logs.not_sent') : '—' }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <div style="padding:0 16px 12px"><x-rq-pager :page="$rows" /></div>
        @endif
    </x-admin.card>

    <p class="ad-hint" style="margin-block-start:10px">{{ __('admin/otp_logs.retention') }}</p>
</div>
