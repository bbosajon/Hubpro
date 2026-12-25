<div class="bo-section-label mb-1">{{ translate('Sales performance') }}</div>
<div class="bo-section-caption">{{ translate('Where sales are coming from, by module and by store') }}</div>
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
                <h3 class="bo-panel__title">{{ translate('Top performing stores') }}</h3>
                <a href="{{ route('admin.analytics.vendor-report') }}" class="bo-section-link">{{ translate('Vendor report') }} <i class="fi fi-rr-arrow-small-right"></i></a>
            </div>
            @if(count($topStores))
                <div class="bo-ranking">
                    @foreach($topStores as $index => $store)
                        <div class="bo-ranking__item">
                            <span class="bo-ranking__rank">{{ $index + 1 }}</span>
                            <div class="bo-ranking__body">
                                <div class="bo-ranking__name">{{ $store['name'] }}</div>
                                <div class="bo-ranking__sub">{{ translate(':percent% share', ['percent' => $store['share']]) }}</div>
                            </div>
                            <div class="bo-ranking__value">
                                <div title="{{ $store['full_value'] }}">{{ $store['value'] }}</div>
                                @include('admin-views.analytics.partials._growth-badge', ['growth' => $store['growth']])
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
