@props(['documents'])

@foreach (\App\Domains\Verification\Support\PaperComparison::of($documents) as $paper)
    <div class="ad-table-wrap" wire:key="paper-read-{{ $paper['id'] }}">
        <table class="ad-table ad-table--dense" style="margin-block-start:8px">
            <caption class="ad-hint" style="text-align:start">
                {{ __('admin.paper_read.title', ['paper' => $paper['label']]) }}
                @if ($paper['confidence'] !== null) · {{ __('admin.paper_read.confidence', ['percent' => $paper['confidence']]) }} @endif
                @if ($paper['nameMatches'] !== null) · {{ __('admin.paper_read.'.($paper['nameMatches'] ? 'name_found' : 'name_missing')) }} @endif
            </caption>
            <thead>
                <tr><th></th><th>{{ __('admin.paper_read.read') }}</th><th>{{ __('admin.paper_read.typed') }}</th></tr>
            </thead>
            <tbody>
            @foreach ($paper['rows'] as $row)
                <tr>
                    <th scope="row">{{ __('admin.paper_read.fields.'.$row['field']) }}</th>
                    <td dir="auto"><bdi>{{ $row['read'] ?? '—' }}</bdi></td>
                    <td dir="auto">
                        <bdi>{{ $row['typed'] ?? '—' }}</bdi>
                        @if ($row['differs']) <span class="ad-chip ad-chip--warn">{{ __('admin.paper_read.differs') }}</span> @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endforeach
