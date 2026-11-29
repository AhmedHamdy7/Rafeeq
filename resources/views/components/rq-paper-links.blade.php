@props(['documents'])

<div class="ad-row" style="margin-block-start:8px">
    @foreach ($documents as $document)
        @if (! $document->purged_at)
            @php($isCarPaper = $document instanceof \App\Domains\Driver\Models\VehicleDocument)
            <a class="ad-btn ad-btn--sm" target="_blank" rel="noopener" wire:key="paper-link-{{ $document->id }}"
               href="{{ route($isCarPaper ? 'admin.files.vehicle-document' : 'admin.files.document', $document->id) }}"><x-admin.icon name="file" size="14" />{{ __('admin.files.open', ['what' => $isCarPaper ? __('admin.details.values.'.$document->type->value) : __('admin.files.kinds.'.$document->kind->value)]) }}</a>
        @endif
    @endforeach
</div>
