<div class="bo-panel bo-tax-customer">
    <div>
        <h3 class="bo-panel__title">{{ translate('Tax on refund') }}</h3>
        <div class="bo-tax-customer__caption">{{ translate('Tax reversed when returned orders were refunded') }}</div>
    </div>
    <div class="bo-tax-customer__stats">
        <div class="bo-tax-customer__stat"><div class="bo-tax-customer__label">{{ translate('Tax refunded') }}</div><strong class="bo-tax-customer__value bo-text-amber" title="{{ $returns['full_tax'] }}">{{ $returns['tax'] }}</strong></div>
        <div class="bo-tax-customer__stat"><div class="bo-tax-customer__label">{{ translate('Refunded products') }}</div><strong class="bo-tax-customer__value">{{ $returns['products'] }}</strong></div>
        <div class="bo-tax-customer__stat"><div class="bo-tax-customer__label">{{ translate('Vs previous period') }}</div>@include('admin-views.analytics.partials._growth-badge', ['growth' => $returns['growth']])</div>
        <div class="bo-tax-customer__stat"><div class="bo-tax-customer__label">{{ translate('Module') }}</div><span class="bo-tax-module-pill">{{ $returns['module'] }}</span></div>
    </div>
</div>
