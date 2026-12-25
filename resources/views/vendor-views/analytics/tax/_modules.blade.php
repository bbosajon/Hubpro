<div class="bo-section-label mb-1">{{ translate('Tax by module') }}</div>
<div class="bo-section-caption">{{ translate('Where your tax comes from, as a share of one total') }}</div>
<div class="row bo-row-gap">
    <div class="col-12">
        <div class="bo-panel">
            <h3 class="bo-panel__title">{{ translate('Tax by module') }}</h3>
            <div class="bo-tax-bars bo-tax-bars--module">
                @foreach($moduleTax['rows'] as $row)
                    <div class="bo-tax-bars__item">
                        <div class="bo-bar__row">
                            <span class="bo-bar__name text-capitalize">{{ $row['label'] }}</span>
                            <span class="bo-tax-bars__values"><span class="bo-bar__meta">{{ $row['share'] }}%</span>@include('admin-views.analytics.partials._growth-badge', ['growth' => $row['growth']])<span class="bo-bar__amount" title="{{ $row['full_value'] }}">{{ $row['value'] }}</span></span>
                        </div>
                        <div class="bo-bar__track bo-bar__track--thick"><div class="bo-bar__fill bo-bar__fill--{{ $row['key'] }}" style="width: {{ $row['share'] }}%"></div></div>
                    </div>
                @endforeach
            </div>
            <div class="bo-tax-footer">
                <span>{{ translate('Tax added at checkout or included in price') }}</span>
                <strong class="bo-tax-footer__total" title="{{ $moduleTax['full_total'] }}">{{ translate('Total') }} {{ $moduleTax['total'] }}</strong>
            </div>
        </div>
    </div>
</div>
