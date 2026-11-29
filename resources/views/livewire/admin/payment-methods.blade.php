<div>
    <x-admin.page-head :title="__('admin/payment_methods.title')" :sub="__('admin/payment_methods.sub')">
        <button type="button" class="ad-btn ad-btn--primary" wire:click="create">{{ __('admin/payment_methods.add') }}</button>
    </x-admin.page-head>

    @if (session('status'))
        <p class="ad-flash" role="status"><x-admin.icon name="check" />{{ session('status') }}</p>
    @endif

    @if ($formOpen)
        <x-admin.card :title="$editing === null ? __('admin/payment_methods.add') : __('admin/payment_methods.edit')" bar>
            <form wire:submit="save">
                <div class="ad-grid ad-grid--2">
                    @if ($editing === null)
                        <div class="ad-field">
                            <label class="ad-label" for="pm-key">{{ __('admin/payment_methods.key') }}</label>
                            <input id="pm-key" class="ad-input ad-mono" dir="ltr" wire:model="key" required>
                            <span class="ad-hint">{{ __('admin/payment_methods.key_hint') }}</span>
                            @error('key') <span class="ad-error">{{ $message }}</span> @enderror
                        </div>
                    @endif
                    <div class="ad-field">
                        <label class="ad-label" for="pm-type">{{ __('admin/payment_methods.type') }}</label>
                        <input id="pm-type" class="ad-input ad-mono" dir="ltr" wire:model.live="type" list="pm-types" required>
                        <datalist id="pm-types"><option value="instapay"><option value="vodafone_cash"></datalist>
                        <span class="ad-hint">{{ __('admin/payment_methods.type_hint') }}</span>
                        @error('type') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="pm-label">{{ __('admin/payment_methods.label') }}</label>
                        <input id="pm-label" class="ad-input" dir="auto" wire:model="label" required>
                        @error('label') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="pm-label-ar">{{ __('admin/payment_methods.label_ar') }}</label>
                        <input id="pm-label-ar" class="ad-input" dir="rtl" wire:model="labelAr">
                        @error('labelAr') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="pm-subtitle">{{ __('admin/payment_methods.subtitle') }}</label>
                        <input id="pm-subtitle" class="ad-input" dir="auto" wire:model="subtitle">
                        @error('subtitle') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="pm-subtitle-ar">{{ __('admin/payment_methods.subtitle_ar') }}</label>
                        <input id="pm-subtitle-ar" class="ad-input" dir="rtl" wire:model="subtitleAr">
                        @error('subtitleAr') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="pm-pay-to">{{ __('admin/payment_methods.pay_to') }}</label>
                        <input id="pm-pay-to" class="ad-input ad-mono" dir="ltr" wire:model="payTo" required>
                        @error('payTo') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="pm-open-url">{{ __('admin/payment_methods.open_url') }}</label>
                        <input id="pm-open-url" class="ad-input ad-mono" dir="ltr" wire:model="openUrl" placeholder="https://ipn.eg/S/…">
                        <span class="ad-hint">{{ __('admin/payment_methods.open_url_hint') }}</span>
                        @error('openUrl') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="pm-ussd">{{ __('admin/payment_methods.ussd') }}</label>
                        <input id="pm-ussd" class="ad-input ad-mono" dir="ltr" wire:model="ussdTemplate" placeholder="*9*7*{payTo}*{amount}#">
                        <span class="ad-hint">{{ __('admin/payment_methods.ussd_hint') }}</span>
                        @error('ussdTemplate') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="pm-logo">{{ __('admin/payment_methods.logo_url') }}</label>
                        <input id="pm-logo" class="ad-input ad-mono" dir="ltr" wire:model="logoUrl">
                        @error('logoUrl') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="pm-instructions">{{ __('admin/payment_methods.instructions') }}</label>
                        <textarea id="pm-instructions" class="ad-textarea" dir="auto" rows="2" wire:model="instructions"></textarea>
                        <span class="ad-hint">{{ __('admin/payment_methods.instructions_hint') }}</span>
                        @error('instructions') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="pm-instructions-ar">{{ __('admin/payment_methods.instructions_ar') }}</label>
                        <textarea id="pm-instructions-ar" class="ad-textarea" dir="rtl" rows="2" wire:model="instructionsAr"></textarea>
                        @error('instructionsAr') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <label class="ad-label" for="pm-position">{{ __('admin/payment_methods.position') }}</label>
                        <input id="pm-position" class="ad-input ad-num" dir="ltr" inputmode="numeric" wire:model="position" required>
                        <span class="ad-hint">{{ __('admin/payment_methods.position_hint') }}</span>
                        @error('position') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <label class="ad-field" style="flex-direction:row;align-items:center;gap:8px">
                        <input type="checkbox" wire:model="active">
                        <span>{{ __('admin/payment_methods.active') }}</span>
                    </label>
                </div>
                <div class="ad-row">
                    <button type="submit" class="ad-btn ad-btn--primary" wire:loading.attr="disabled">{{ __('admin/payment_methods.save') }}</button>
                    <button type="button" class="ad-btn ad-btn--quiet" wire:click="cancel">{{ __('admin.queue.cancel') }}</button>
                </div>
            </form>
        </x-admin.card>
    @endif

    <x-admin.card flush>
        @if ($methods->isEmpty())
            <x-admin.state kind="empty" :title="__('admin/payment_methods.empty')" />
        @else
            <div class="ad-table-wrap"><table class="ad-table ad-table--cards">
                <thead><tr>
                    <th>{{ __('admin/payment_methods.position') }}</th>
                    <th>{{ __('admin/payment_methods.label') }}</th>
                    <th>{{ __('admin/payment_methods.pay_to') }}</th>
                    <th>{{ __('admin/payment_methods.state') }}</th>
                    <th class="ad-end"></th>
                </tr></thead>
                <tbody>
                @foreach ($methods as $method)
                    <tr wire:key="payment-method-{{ $method->id }}">
                        <td data-label="{{ __('admin/payment_methods.position') }}" class="ad-num">{{ $method->position }}</td>
                        <td data-label="{{ __('admin/payment_methods.label') }}"><bdi>{{ $method->label }}</bdi>@if ($method->label_ar) · <bdi dir="rtl">{{ $method->label_ar }}</bdi>@endif <span class="ad-muted ad-mono">{{ $method->key }} · {{ $method->type }}</span></td>
                        <td data-label="{{ __('admin/payment_methods.pay_to') }}" class="ad-mono" dir="ltr">{{ $method->pay_to !== '' ? $method->pay_to : '—' }}</td>
                        <td data-label="{{ __('admin/payment_methods.state') }}"><span @class(['ad-chip', 'ad-chip--ok' => $method->active && $method->pay_to !== '', 'ad-chip--plain' => ! $method->active || $method->pay_to === ''])>{{ $method->active && $method->pay_to !== '' ? __('admin/payment_methods.on') : __('admin/payment_methods.off') }}</span></td>
                        <td class="ad-end">
                            @if ($confirmingDelete === $method->id)
                                <button type="button" class="ad-btn ad-btn--xs ad-btn--dangerline" wire:click="delete">{{ __('admin/payment_methods.confirm_delete') }}</button>
                                <button type="button" class="ad-btn ad-btn--xs ad-btn--quiet" wire:click="cancel">{{ __('admin.queue.cancel') }}</button>
                            @else
                                <button type="button" class="ad-btn ad-btn--xs" wire:click="edit('{{ $method->id }}')">{{ __('admin/payment_methods.edit') }}</button>
                                <button type="button" class="ad-btn ad-btn--xs ad-btn--dangerline" wire:click="confirmDelete('{{ $method->id }}')">{{ __('admin/payment_methods.delete') }}</button>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-admin.card>
</div>
