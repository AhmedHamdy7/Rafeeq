@props(['vehicle', 'model'])

@php($proposed = \App\Domains\Driver\Support\CarLicencePapers::plate($vehicle))

<div class="ad-field">
    <label class="ad-label" for="plate-{{ $vehicle->id }}">{{ __('admin.paper_read.plate_for_riders') }}</label>
    <input id="plate-{{ $vehicle->id }}" class="ad-input" type="text" dir="auto" maxlength="20"
           placeholder="{{ $proposed ?? $vehicle->plate_number }}" wire:model="{{ $model }}">
    <span class="ad-hint">{{ __('admin.paper_read.plate_hint') }}</span>
    @error($model) <span class="ad-error">{{ $message }}</span> @enderror
</div>

@php($licenceSeats = \App\Domains\Driver\Support\CarLicencePapers::seats($vehicle))
@if ($licenceSeats !== null)
    <span class="ad-hint">{{ __('admin.paper_read.licence_seats', ['count' => $licenceSeats]) }}</span>
@endif
