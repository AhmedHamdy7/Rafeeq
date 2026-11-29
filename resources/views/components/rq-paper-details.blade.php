@props(['documents'])

@foreach ($documents as $document)
    @if ($document->details)
        <div class="ad-table-wrap" wire:key="paper-details-{{ $document->id }}">
            <table class="ad-table ad-table--dense" style="margin-block-start:8px">
                <caption class="ad-hint" style="text-align:start">
                    {{ __('admin.paper_details.title', ['paper' => $document instanceof \App\Domains\Driver\Models\VehicleDocument ? __('admin.details.values.'.$document->type->value) : __('admin.files.kinds.'.$document->kind->value)]) }}
                </caption>
                <tbody>
                @foreach (\App\Domains\Verification\Support\PaperDetails::FIELDS as $field)
                    @if (isset($document->details[$field]))
                        <tr>
                            <th scope="row" style="text-align:start;inline-size:45%;padding:6px 12px;font-weight:400" class="ad-muted">{{ __('admin.paper_details.fields.'.$field) }}</th>
                            <td dir="auto"><bdi>{{ $document->details[$field] }}</bdi></td>
                        </tr>
                    @endif
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endforeach
