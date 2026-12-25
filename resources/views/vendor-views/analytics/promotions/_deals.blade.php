<div class="bo-vendor-promotions__section">
    <div>
        <h3 class="bo-vendor-promotions__title">{{ translate('My products in admin deals') }}</h3>
        <div class="bo-vendor-promotions__caption">{{ translate('Admin deals and clearance sales that include your products') }}</div>
    </div>
    <div class="bo-vendor-promotions__card">
        @if(count($deals))
            <div class="bo-table-wrap">
                <table class="bo-table">
                    <thead>
                    <tr>
                        <th>{{ translate('Deal') }}</th>
                        <th>{{ translate('Type') }}</th>
                        <th>{{ translate('Products enrolled') }}</th>
                        <th>{{ translate('Orders') }}</th>
                        <th>{{ translate('Sales') }}</th>
                        <th>{{ translate('Sales per discount dollar') }}</th>
                        <th>{{ translate('Starts') }}</th>
                        <th>{{ translate('Ends') }}</th>
                        <th>{{ translate('Status') }}</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($deals as $row)
                        <tr>
                            <td class="bo-vendor-promotions__link">{{ $row['title'] }}</td>
                            <td>{{ $row['type'] }}</td>
                            <td>{{ $row['products'] }}</td>
                            <td>{{ $row['orders'] }}</td>
                            <td>{{ $row['sales'] }}</td>
                            <td>{{ $row['sales_per_discount'] }}</td>
                            <td class="bo-vendor-promotions__date">{{ $row['start'] }}</td>
                            <td class="bo-vendor-promotions__date">{{ $row['end'] }}</td>
                            <td><span class="bo-status__pill bo-status-pill--{{ $row['status'][0] }}">{{ $row['status'][1] }}</span></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <div class="bo-empty">{{ translate('None of your products are in a deal in this period') }}</div>
        @endif
        <div class="bo-vendor-promotions__footer">{{ translate('Orders placed before 16.7 are not linked to a deal.') }}</div>
    </div>
</div>
