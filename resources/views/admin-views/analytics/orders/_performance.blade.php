<div class="bo-section-label mb-1">{{ translate('Order performance') }}</div>
<div class="bo-section-caption">{{ translate('Where orders come from, by module and by store') }}</div>
<div class="row bo-row-gap">
    @foreach([['title' => translate('Orders by module'), 'rows' => $moduleOrders], ['title' => translate('Top performing stores'), 'rows' => $topStores]] as $block)
        <div class="col-lg-6">
            <div class="bo-panel">
                <div class="bo-panel__head"><h3 class="bo-panel__title">{{ $block['title'] }}</h3></div>
                @if(count($block['rows']))
                    <div class="bo-bars">
                        @foreach($block['rows'] as $index => $row)
                            <div>
                                <div class="bo-bar__row">
                                    <span class="bo-bar__meta">{{ $index + 1 }}</span>
                                    <span class="bo-bar__name">{{ $row['label'] }}</span>
                                    <span class="bo-bar__meta">{{ $row['share'] }}%</span>
                                    <span class="bo-bar__amount" title="{{ $row['full_value'] }}">{{ $row['value'] }}</span>
                                </div>
                                <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--indigo" style="width: {{ $row['share'] }}%"></div></div>
                            </div>
                        @endforeach
                    </div>
                @else
                    <div class="bo-empty">{{ translate('No orders in this period') }}</div>
                @endif
            </div>
        </div>
    @endforeach
</div>
