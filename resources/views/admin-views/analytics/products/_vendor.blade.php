<div class="bo-section-label mb-1">{{ translate('Vendor product performance') }}</div>
<div class="bo-section-caption">{{ translate('Activity and rankings of products sold by marketplace vendors') }}</div>
<div class="bo-kpis bo-kpis--3 mb-3">
    @foreach($vendor['cards'] as $card)
        <div class="bo-kpi">
            <div class="bo-kpi__label bo-text-blue">{{ $card['label'] }}</div>
            <div class="bo-kpi__value bo-kpi__value--md bo-text-blue">{{ $card['value'] }}</div>
            <div class="bo-bar__meta">{{ $card['note'] }}</div>
        </div>
    @endforeach
</div>
<div class="bo-panel bo-top-products mb-4">
    <div class="bo-panel__head">
        <h3 class="bo-panel__title">{{ translate('Top performing vendor products') }}</h3>
        @if($vendorProductListUrl)
            <a href="{{ $vendorProductListUrl }}" class="bo-section-link">{{ translate('View all vendor products') }} <i class="fi fi-rr-arrow-small-right"></i></a>
        @endif
    </div>
    @if(count($vendor['top']))
        <div class="bo-table-wrap">
            <table class="bo-table">
                <thead>
                <tr>
                    <th>{{ translate('Rank') }}</th>
                    <th>{{ translate('Product') }}</th>
                    <th>{{ translate('Vendor') }}</th>
                    <th>{{ translate('Category') }}</th>
                    <th class="text-end">{{ translate('Sales') }}</th>
                    <th class="text-end">{{ translate('Orders') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach($vendor['top'] as $index => $row)
                    <tr>
                        <td class="bo-table__rank {{ $index < 2 ? 'bo-table__rank--top' : '' }}">{{ $index + 1 }}</td>
                        <td>{{ $row['name'] }}</td>
                        <td>{{ $row['store'] }}</td>
                        <td>{{ $row['category'] }}</td>
                        <td class="text-end font-weight-bold" title="{{ $row['full_sales'] }}">{{ $row['sales'] }}</td>
                        <td class="text-end">{{ $row['orders'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @else
        <div class="bo-empty">{{ translate('No vendor sales in this period') }}</div>
    @endif
</div>
