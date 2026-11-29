@props(['verificationId'])

<div class="ad-field" style="margin-block-start:8px">
    <label class="ad-label" for="end-date-{{ $verificationId }}">{{ __('admin.paper_details.corrections.expiresAt') }}</label>
    <input id="end-date-{{ $verificationId }}" class="ad-input" type="date" wire:model="endDates.{{ $verificationId }}">
    <span class="ad-hint">{{ __('admin.paper_details.end_date_hint') }}</span>
    @error('endDates.'.$verificationId) <span class="ad-error">{{ $message }}</span> @enderror
</div>
