<div>
    <x-admin.page-head :title="__('admin/starter_places.title')" :sub="__('admin/starter_places.sub')">
        <button type="button" class="ad-btn ad-btn--primary" wire:click="create">{{ __('admin/starter_places.add') }}</button>
    </x-admin.page-head>

    @if (session('status'))
        <p class="ad-flash" role="status"><x-admin.icon name="check" />{{ session('status') }}</p>
    @endif

    @if ($formOpen)
        <x-admin.card :title="$editing === null ? __('admin/starter_places.add') : __('admin/starter_places.edit')" bar>
            <form wire:submit="save">
                <div class="ad-grid ad-grid--2">
                    <div class="ad-field">
                        <label class="ad-label" for="sp-label">{{ __('admin/starter_places.label') }}</label>
                        <input id="sp-label" class="ad-input" dir="auto" wire:model="label" required>
                        @error('label') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="sp-label-ar">{{ __('admin/starter_places.label_ar') }}</label>
                        <input id="sp-label-ar" class="ad-input" dir="rtl" wire:model="labelAr">
                        @error('labelAr') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="sp-area">{{ __('admin/starter_places.area') }}</label>
                        <input id="sp-area" class="ad-input" dir="auto" wire:model="areaLabel">
                        @error('areaLabel') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="sp-area-ar">{{ __('admin/starter_places.area_ar') }}</label>
                        <input id="sp-area-ar" class="ad-input" dir="rtl" wire:model="areaLabelAr">
                        @error('areaLabelAr') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="sp-lat">{{ __('admin/starter_places.lat') }}</label>
                        <input id="sp-lat" class="ad-input ad-num" dir="ltr" inputmode="decimal" placeholder="30.0714" wire:model="lat" required>
                        @error('lat') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="sp-lng">{{ __('admin/starter_places.lng') }}</label>
                        <input id="sp-lng" class="ad-input ad-num" dir="ltr" inputmode="decimal" placeholder="30.9716" wire:model="lng" required>
                        @error('lng') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="sp-order">{{ __('admin/starter_places.order') }}</label>
                        <input id="sp-order" class="ad-input ad-num" dir="ltr" inputmode="numeric" wire:model="sortOrder" required>
                        <span class="ad-hint">{{ __('admin/starter_places.order_hint') }}</span>
                        @error('sortOrder') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <label class="ad-field" style="flex-direction:row;align-items:center;gap:8px">
                        <input type="checkbox" wire:model="active">
                        <span>{{ __('admin/starter_places.active') }}</span>
                    </label>
                </div>
                <div class="ad-row">
                    <button type="submit" class="ad-btn ad-btn--primary" wire:loading.attr="disabled">{{ __('admin/starter_places.save') }}</button>
                    <button type="button" class="ad-btn ad-btn--quiet" wire:click="cancel">{{ __('admin.queue.cancel') }}</button>
                </div>
            </form>
        </x-admin.card>
    @endif

    <x-admin.card flush>
        @if ($places->isEmpty())
            <x-admin.state kind="empty" :title="__('admin/starter_places.empty')" />
        @else
            <div class="ad-table-wrap"><table class="ad-table ad-table--cards">
                <thead><tr>
                    <th>{{ __('admin/starter_places.order') }}</th>
                    <th>{{ __('admin/starter_places.label') }}</th>
                    <th>{{ __('admin/starter_places.area') }}</th>
                    <th>{{ __('admin/starter_places.point') }}</th>
                    <th>{{ __('admin/starter_places.state') }}</th>
                    <th class="ad-end"></th>
                </tr></thead>
                <tbody>
                @foreach ($places as $place)
                    <tr wire:key="starter-place-{{ $place->id }}">
                        <td data-label="{{ __('admin/starter_places.order') }}" class="ad-num">{{ $place->sort_order }}</td>
                        <td data-label="{{ __('admin/starter_places.label') }}"><bdi>{{ $place->label }}</bdi>@if ($place->label_ar) · <bdi dir="rtl">{{ $place->label_ar }}</bdi>@endif</td>
                        <td data-label="{{ __('admin/starter_places.area') }}">@if ($place->area_label)<bdi>{{ $place->area_label }}</bdi>@else — @endif @if ($place->area_label_ar) · <bdi dir="rtl">{{ $place->area_label_ar }}</bdi>@endif</td>
                        <td data-label="{{ __('admin/starter_places.point') }}" class="ad-num" dir="ltr">{{ number_format((float) $place->lat, 5) }}, {{ number_format((float) $place->lng, 5) }}</td>
                        <td data-label="{{ __('admin/starter_places.state') }}"><span @class(['ad-chip', 'ad-chip--ok' => $place->active, 'ad-chip--plain' => ! $place->active])>{{ $place->active ? __('admin/starter_places.on') : __('admin/starter_places.off') }}</span></td>
                        <td class="ad-end">
                            @if ($confirmingDelete === $place->id)
                                <button type="button" class="ad-btn ad-btn--xs ad-btn--dangerline" wire:click="delete">{{ __('admin/starter_places.confirm_delete') }}</button>
                                <button type="button" class="ad-btn ad-btn--xs ad-btn--quiet" wire:click="cancel">{{ __('admin.queue.cancel') }}</button>
                            @else
                                <button type="button" class="ad-btn ad-btn--xs" wire:click="edit('{{ $place->id }}')">{{ __('admin/starter_places.edit') }}</button>
                                <button type="button" class="ad-btn ad-btn--xs ad-btn--dangerline" wire:click="confirmDelete('{{ $place->id }}')">{{ __('admin/starter_places.delete') }}</button>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-admin.card>
</div>
