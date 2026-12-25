<div class="bo-section-label mb-1">{{ translate('Payment and delivery') }}</div>
<div class="bo-section-caption">{{ translate('How your customers pay, and who delivered their orders') }}</div>
<div class="row bo-row-gap">
    @foreach([['title' => translate('Payment method'), 'rows' => $paymentSplit, 'empty' => translate('No orders in this period')], ['title' => translate('Delivered by'), 'rows' => $deliverySplit, 'empty' => translate('No delivered orders in this period')]] as $block)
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
                    <div class="bo-empty">{{ $block['empty'] }}</div>
                @endif
            </div>
        </div>
    @endforeach
</div>
