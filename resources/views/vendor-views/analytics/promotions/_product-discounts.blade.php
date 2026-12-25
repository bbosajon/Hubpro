<div class="bo-vendor-promotions__section">
    <div>
        <h3 class="bo-vendor-promotions__title">{{ translate('Product discounts') }}</h3>
        <div class="bo-vendor-promotions__caption">{{ translate('Discounts set on your products, as applied to your order lines. Percentage or flat follows each product\'s current discount type; lines of deleted products are left out of those two rows.') }}</div>
    </div>
    <div class="bo-kpis bo-kpis--3 bo-vendor-promotions__metrics">
        @foreach($productDiscounts['tiles'] as $tile)
            <div class="bo-kpi"><div class="bo-kpi__label">{{ $tile['label'] }}</div><div class="bo-kpi__value mb-0 {{ $tile['tone'] }}"><span @isset($tile['full_value']) title="{{ $tile['full_value'] }}" @endisset>{{ $tile['value'] }}</span></div></div>
        @endforeach
    </div>
    <div class="bo-vendor-promotions__card">
        <div class="bo-table-wrap">
            <table class="bo-table">
                <thead>
                <tr>
                    <th>{{ translate('Discount depth or type') }}</th>
                    <th>{{ translate('Products') }}</th>
                    <th>{{ translate('Discounted orders') }}</th>
                    <th>{{ translate('Sales') }}</th>
                    <th>{{ translate('Discount funded') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach($productDiscounts['rows'] as $row)
                    <tr>
                        <td class="bo-vendor-promotions__link">{{ $row['label'] }}</td>
                        <td>{{ $row['products'] }}</td>
                        <td>{{ $row['orders'] }}</td>
                        <td class="bo-vendor-promotions__strong">{{ $row['sales'] }}</td>
                        <td class="bo-vendor-promotions__strong bo-text-bad">{{ $row['discount'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="bo-vendor-promotions__footer">{{ translate('Depth is the line discount divided by the line value before discount.') }}</div>
    </div>
</div>
