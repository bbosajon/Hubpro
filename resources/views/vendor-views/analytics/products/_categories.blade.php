<div class="bo-section-label mb-1 mt-4">{{ translate('Products by category') }}</div>
<div class="bo-section-caption">{{ translate('Product count and sales in each category') }}</div>
<div class="bo-kpis bo-kpis--3 mb-3">
    @foreach($categories['cards'] as $card)
        <div class="bo-kpi bo-tint-blue">
            <div class="bo-kpi__label bo-text-blue">{{ $card['label'] }}</div>
            <div class="bo-kpi__value bo-kpi__value--md bo-text-blue">{{ $card['value'] }}</div>
            <div class="bo-bar__meta">{{ $card['note'] }}</div>
        </div>
    @endforeach
</div>
<div class="bo-panel bo-top-products bo-category-breakdown mb-4">
    <div class="bo-panel__head">
        <h3 class="bo-panel__title">{{ translate('Category breakdown') }}</h3>
    </div>
    @if(count($categories['rows']))
        <div class="bo-table-wrap">
            <table class="bo-table">
                <thead>
                <tr>
                    <th>{{ translate('Rank') }}</th>
                    <th>{{ translate('Category') }}</th>
                    <th>{{ translate('Products') }}</th>
                    <th>{{ translate('Active') }}</th>
                    <th class="text-end">{{ translate('Sales') }}</th>
                    <th class="text-end">{{ translate('Units sold') }}</th>
                    <th class="text-end">{{ translate('Share') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach($categories['rows'] as $index => $row)
                    <tr>
                        <td class="bo-table__rank {{ $index < 2 ? 'bo-table__rank--top' : '' }}">{{ $index + 1 }}</td>
                        <td>{{ $row['name'] }}</td>
                        <td>{{ $row['products'] }}</td>
                        <td>{{ $row['active'] }}</td>
                        <td class="text-end font-weight-bold" title="{{ $row['full_sales'] }}">{{ $row['sales'] }}</td>
                        <td class="text-end">{{ $row['units'] }}</td>
                        <td class="text-end">{{ $row['share'] }}%</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @else
        <div class="bo-empty">{{ translate('No products found') }}</div>
    @endif
</div>
