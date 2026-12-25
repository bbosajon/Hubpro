<div class="row bo-row-gap">
    <div class="col-lg-6">
        <div class="bo-panel h-100 mb-0">
            <div class="bo-panel__head"><h3 class="bo-panel__title">{{ translate('Expense calculation') }}</h3></div>
            @if(count($calculation['rows']))
                <div class="bo-vendor-expenses__rows">
                    @foreach([...$calculation['rows'], $calculation['total']] as $row)
                        <div>
                            <div class="bo-bar__row"><span class="bo-bar__name {{ $loop->last ? 'font-weight-bold' : '' }}">{{ $row['label'] }} · {{ $row['orders'] }}</span><span class="bo-bar__meta">{{ $row['share'] }}%</span><span class="bo-bar__amount" title="{{ $row['full_value'] }}">{{ $row['value'] }}</span></div>
                            <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--{{ $row['tone'] }}" style="width: {{ $row['bar'] }}%"></div></div>
                        </div>
                    @endforeach
                </div>
                <div class="bo-callout bo-tint-bad mt-4 bo-vendor-expenses__spend">
                    <span class="bo-vendor-expenses__spend-title">{{ translate('You spend') }}</span>
                    <span class="bo-vendor-expenses__spend-figure">{{ $calculation['spend_text'][0] }}<strong>{{ $calculation['per_unit'] }}</strong>{{ $calculation['spend_text'][1] }}</span>
                </div>
            @else
                <div class="bo-empty">{{ translate('No expenses in this period') }}</div>
            @endif
        </div>
    </div>
    <div class="col-lg-6 d-flex flex-column bo-vendor-expenses__side">
        @foreach([['title' => translate('Top coupons'), 'rows' => $topCoupons, 'empty' => translate('No coupons used in this period')], ['title' => translate('By module'), 'rows' => $byModule, 'empty' => translate('No expenses in this period')]] as $block)
            <div class="bo-panel mb-0 flex-fill">
                <div class="bo-panel__head"><h3 class="bo-panel__title">{{ $block['title'] }}</h3></div>
                @forelse($block['rows'] as $row)
                    <div class="mb-2">
                        <div class="bo-bar__row"><span class="bo-bar__name">{{ $row['label'] }}@if($row['orders']) · {{ $row['orders'] }}@endif</span><span class="bo-bar__meta">{{ $row['share'] }}%</span><span class="bo-bar__amount" title="{{ $row['full_value'] }}">{{ $row['value'] }}</span></div>
                        <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--{{ $row['tone'] }}" style="width: {{ $row['bar'] }}%"></div></div>
                    </div>
                @empty
                    <div class="bo-empty">{{ $block['empty'] }}</div>
                @endforelse
            </div>
        @endforeach
    </div>
</div>
