<div class="bo-section-label mb-1">{{ translate('Sales performance') }}</div>
<div class="bo-section-caption">{{ translate('Where your sales come from, by module and by category') }}</div>
<div class="row bo-row-gap">
    <div class="col-lg-6">
        <div class="bo-panel">
            <div class="bo-panel__head"><h3 class="bo-panel__title">{{ translate('Sales by module') }}</h3></div>
            <div class="bo-bars">
                @foreach($moduleSales as $row)
                    <div>
                        <div class="bo-bar__row">
                            <span class="bo-bar__name"><span class="bo-module-badge bo-module-badge--{{ $row['key'] }}">{{ $row['label'] }}</span></span>
                            <span class="bo-bar__meta">{{ $row['share'] }}%</span>
                            @include('admin-views.analytics.partials._growth-badge', ['growth' => $row['growth']])
                            <span class="bo-bar__amount" title="{{ $row['full_value'] }}">{{ $row['value'] }}</span>
                        </div>
                        <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--{{ $row['key'] }}" style="width: {{ $row['share'] }}%"></div></div>
                    </div>
                @endforeach
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="bo-panel">
            <div class="bo-panel__head">
                <div>
                    <h3 class="bo-panel__title">{{ translate('Top categories') }}</h3>
                    <div class="bo-section-caption mb-0 mt-0">{{ translate('Item sales, before shipping, tax and coupon discounts') }}</div>
                </div>
            </div>
            @if(count($categories))
                <div class="bo-bars bo-category-bars">
                    @foreach($categories as $index => $row)
                        <div class="bo-category-bar">
                            <span class="bo-category-bar__rank">{{ $index + 1 }}</span>
                            <div class="bo-category-bar__body">
                                <div class="bo-bar__row">
                                    <span class="bo-bar__name">{{ $row['name'] }}</span>
                                    <span class="bo-bar__meta">{{ $row['share'] }}%</span>
                                    @include('admin-views.analytics.partials._growth-badge', ['growth' => $row['growth']])
                                    <span class="bo-bar__amount" title="{{ $row['full_value'] }}">{{ $row['value'] }}</span>
                                </div>
                                <div class="bo-bar__track"><div class="bo-bar__fill" style="width: {{ $row['bar'] }}%"></div></div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @else
                <div class="bo-empty">{{ translate('No sales in this period') }}</div>
            @endif
        </div>
    </div>
</div>
