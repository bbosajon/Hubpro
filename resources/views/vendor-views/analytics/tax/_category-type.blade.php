<div class="bo-section-label mb-1">{{ translate('Tax by category and type') }}</div>
<div class="bo-section-caption">{{ translate('Tax on the same delivered orders, by how it was set up, with your top items and categories. Tax on delivery charges is left out here.') }}</div>
<div class="bo-tax-breakdown">
    <div class="bo-panel bo-tax-total">
        <div class="bo-tax-total__head">
            <div class="bo-tax-total__figure">
                <div class="bo-tax-total__label">{{ translate('Total tax') }}</div>
                <div class="bo-tax-total__value" title="{{ $setupTypeTax['full_total'] }}">{{ $setupTypeTax['total'] }}</div>
            </div>
            <div class="bo-tax-total__compare">
                @include('admin-views.analytics.partials._growth-badge', ['growth' => $setupTypeTax['growth']])
                <span>{{ translate('Tax vs prev. period') }}</span>
            </div>
        </div>
        <div class="bo-tax-total__rows">
            @foreach($setupTypeTax['rows'] as $row)
                <div class="bo-tax-total__row bo-tax-total__row--{{ $row['key'] }}">
                    <span>{{ $row['label'] }}</span>
                    <strong title="{{ $row['full_value'] }}">{{ $row['value'] }}</strong>
                </div>
            @endforeach
        </div>
    </div>
    @include('vendor-views.analytics.tax._top-list', ['title' => translate('Top items by tax'), 'rows' => $topItems, 'imageType' => 'backend-product'])
    @include('vendor-views.analytics.tax._top-list', ['title' => translate('Top categories by tax'), 'rows' => $topCategories, 'imageType' => 'backend-category'])
</div>
