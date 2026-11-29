<div>
    <x-admin.page-head :title="__('admin/safe_stops.title')" :sub="__('admin/safe_stops.sub')">
        <button type="button" class="ad-btn ad-btn--primary" wire:click="create">{{ __('admin/safe_stops.add') }}</button>
    </x-admin.page-head>

    @if (session('status'))
        <p class="ad-flash" role="status"><x-admin.icon name="check" />{{ session('status') }}</p>
    @endif

    @if ($formOpen)
        <x-admin.card :title="$editing === null ? __('admin/safe_stops.add') : __('admin/safe_stops.edit')" bar>
            <form wire:submit="save">
                <div class="ad-grid ad-grid--2">
                    <div class="ad-field">
                        <label class="ad-label" for="ss-label">{{ __('admin/safe_stops.label') }}</label>
                        <input id="ss-label" class="ad-input" dir="auto" wire:model="label" required>
                        @error('label') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="ss-label-ar">{{ __('admin/safe_stops.label_ar') }}</label>
                        <input id="ss-label-ar" class="ad-input" dir="rtl" wire:model="labelAr">
                        @error('labelAr') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="ss-lat">{{ __('admin/safe_stops.lat') }}</label>
                        <input id="ss-lat" class="ad-input ad-num" dir="ltr" inputmode="decimal" placeholder="30.0624" wire:model="lat" required>
                        @error('lat') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="ss-lng">{{ __('admin/safe_stops.lng') }}</label>
                        <input id="ss-lng" class="ad-input ad-num" dir="ltr" inputmode="decimal" placeholder="31.3614" wire:model="lng" required>
                        @error('lng') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="ss-place">{{ __('admin/safe_stops.place') }}</label>
                        <input id="ss-place" class="ad-input ad-mono" dir="ltr" wire:model="placeId">
                        <span class="ad-hint">{{ __('admin/safe_stops.place_hint') }}</span>
                        @error('placeId') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <label class="ad-field" style="flex-direction:row;align-items:center;gap:8px">
                        <input type="checkbox" wire:model="active">
                        <span>{{ __('admin/safe_stops.active') }}</span>
                    </label>
                </div>
                <div class="ad-row">
                    <button type="submit" class="ad-btn ad-btn--primary" wire:loading.attr="disabled">{{ __('admin/safe_stops.save') }}</button>
                    <button type="button" class="ad-btn ad-btn--quiet" wire:click="cancel">{{ __('admin.queue.cancel') }}</button>
                </div>
            </form>
        </x-admin.card>
    @endif

    <div class="ad-row" style="margin-block:12px">
        <label class="ad-search" style="flex:1;min-inline-size:200px">
            <x-admin.icon name="search" />
            <input type="search" wire:model.live.debounce.400ms="search"
                   placeholder="{{ __('admin/safe_stops.search') }}" aria-label="{{ __('admin/safe_stops.search') }}">
        </label>
    </div>

    <x-admin.card flush>
        @if ($stops->isEmpty())
            <x-admin.state kind="empty" :title="__('admin/safe_stops.empty')" />
        @else
            <div class="ad-table-wrap"><table class="ad-table ad-table--cards">
                <thead><tr>
                    <th>{{ __('admin/safe_stops.label') }}</th>
                    <th>{{ __('admin/safe_stops.point') }}</th>
                    <th>{{ __('admin/safe_stops.place') }}</th>
                    <th>{{ __('admin/safe_stops.state') }}</th>
                    <th class="ad-end"></th>
                </tr></thead>
                <tbody>
                @foreach ($stops as $stop)
                    <tr wire:key="safe-stop-{{ $stop->id }}">
                        <td data-label="{{ __('admin/safe_stops.label') }}"><bdi>{{ $stop->label }}</bdi>@if ($stop->label_ar) · <bdi dir="rtl">{{ $stop->label_ar }}</bdi>@endif</td>
                        <td data-label="{{ __('admin/safe_stops.point') }}" class="ad-num" dir="ltr">{{ number_format((float) $stop->lat, 5) }}, {{ number_format((float) $stop->lng, 5) }}</td>
                        <td data-label="{{ __('admin/safe_stops.place') }}">{{ $stop->place?->name ?? '—' }}</td>
                        <td data-label="{{ __('admin/safe_stops.state') }}"><span @class(['ad-chip', 'ad-chip--ok' => $stop->active, 'ad-chip--plain' => ! $stop->active])>{{ $stop->active ? __('admin/safe_stops.on') : __('admin/safe_stops.off') }}</span></td>
                        <td class="ad-end">
                            @if ($confirmingDelete === $stop->id)
                                <button type="button" class="ad-btn ad-btn--xs ad-btn--dangerline" wire:click="delete">{{ __('admin/safe_stops.confirm_delete') }}</button>
                                <button type="button" class="ad-btn ad-btn--xs ad-btn--quiet" wire:click="cancel">{{ __('admin.queue.cancel') }}</button>
                            @else
                                <button type="button" class="ad-btn ad-btn--xs" wire:click="edit('{{ $stop->id }}')">{{ __('admin/safe_stops.edit') }}</button>
                                <button type="button" class="ad-btn ad-btn--xs ad-btn--dangerline" wire:click="confirmDelete('{{ $stop->id }}')">{{ __('admin/safe_stops.delete') }}</button>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <x-rq-pager :page="$stops" />
        @endif
    </x-admin.card>
</div>
