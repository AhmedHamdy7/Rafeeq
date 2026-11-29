@props(['vehicle', 'model', 'withEndDate' => true])

<p class="ad-hint" style="margin-block:8px">{{ __('admin.paper_details.corrections_hint') }}</p>
<div class="ad-fields-inline">
    @foreach (['plate' => 'text', 'make' => 'text', 'model' => 'text', 'colour' => 'text', 'seats' => 'number', ...($withEndDate ? ['expiresAt' => 'date'] : [])] as $field => $type)
        <div class="ad-field">
            <label class="ad-label" for="{{ $field }}-{{ $vehicle->id }}">{{ __('admin.paper_details.corrections.'.$field) }}</label>
            <input id="{{ $field }}-{{ $vehicle->id }}" class="ad-input" type="{{ $type }}" dir="auto" wire:model="{{ $model }}.{{ $field }}">
            @error($model.'.'.$field) <span class="ad-error">{{ $message }}</span> @enderror
        </div>
    @endforeach
</div>
