<table>
    <tr><th colspan="{{ $columnCount }}">{{ $title }}</th></tr>
    <tr>
        <th colspan="{{ $filterLabelSpan }}">{{ translate('Filter Criteria').' -' }}</th>
        <td colspan="{{ $columnCount - $filterLabelSpan }}">
            @foreach($filterLines as $filterLine)
                {{ $filterLine }}@if(! $loop->last)<br>@endif
            @endforeach
        </td>
    </tr>
    @unless($isSingleList)
        <tr><td colspan="{{ $columnCount }}"></td></tr>
    @endunless
    @foreach($sections as $section)
        @unless($isSingleList)
            <tr><th colspan="{{ count($section['headers']) }}">{{ $section['title'] }}</th></tr>
        @endunless
        <tr>
            @foreach($section['headers'] as $header)
                <th>{{ $header }}</th>
            @endforeach
        </tr>
        @forelse($section['rows'] as $row)
            <tr>
                @foreach($row as $cell)
                    <td>{{ $cell }}</td>
                @endforeach
            </tr>
        @empty
            <tr><td colspan="{{ count($section['headers']) }}">{{ $emptyLabel }}</td></tr>
        @endforelse
        @if($section['total'] !== null)
            <tr>
                @foreach($section['total'] as $cell)
                    <td>{{ $cell }}</td>
                @endforeach
            </tr>
        @endif
        @unless($isSingleList)
            <tr><td colspan="{{ $columnCount }}"></td></tr>
        @endunless
    @endforeach
</table>
