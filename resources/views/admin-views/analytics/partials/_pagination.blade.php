@if($paginator->hasPages())
    <nav class="bo-pager" aria-label="{{ translate('Pagination') }}">
        @if($paginator->onFirstPage())
            <span class="bo-pager__item disabled" aria-disabled="true">{{ translate('Prev') }}</span>
        @else
            <a href="{{ $paginator->previousPageUrl() }}" class="bo-pager__item" rel="prev">{{ translate('Prev') }}</a>
        @endif
        @foreach($elements as $element)
            @if(is_string($element))
                <span class="bo-pager__item disabled" aria-disabled="true">{{ $element }}</span>
            @endif
            @if(is_array($element))
                @foreach($element as $page => $url)
                    @if($page == $paginator->currentPage())
                        <span class="bo-pager__item active" aria-current="page">{{ $page }}</span>
                    @else
                        <a href="{{ $url }}" class="bo-pager__item">{{ $page }}</a>
                    @endif
                @endforeach
            @endif
        @endforeach
        @if($paginator->hasMorePages())
            <a href="{{ $paginator->nextPageUrl() }}" class="bo-pager__item" rel="next">{{ translate('Next') }}</a>
        @else
            <span class="bo-pager__item disabled" aria-disabled="true">{{ translate('Next') }}</span>
        @endif
    </nav>
@endif
