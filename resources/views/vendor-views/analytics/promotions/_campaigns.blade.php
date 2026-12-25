<div class="bo-vendor-promotions__section">
    <div>
        <h3 class="bo-vendor-promotions__title">{{ translate('Wholesale campaigns') }}</h3>
        <div class="bo-vendor-promotions__caption">{{ translate('Wholesale campaigns you were invited to, and how your products sold in them') }}</div>
    </div>
    <div class="bo-vendor-promotions__card">
        @if(count($campaigns['rows']))
            <div class="bo-table-wrap">
                <table class="bo-table">
                    <thead>
                    <tr>
                        <th>{{ translate('Campaign') }}</th>
                        <th>{{ translate('Start') }}</th>
                        <th>{{ translate('End') }}</th>
                        <th>{{ translate('Products enrolled') }}</th>
                        <th>{{ translate('Orders') }}</th>
                        <th>{{ translate('Sales') }}</th>
                        <th>{{ translate('Participation') }}</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($campaigns['rows'] as $row)
                        <tr>
                            <td class="bo-vendor-promotions__link">{{ $row['title'] }}</td>
                            <td>{{ $row['start'] }}</td>
                            <td>{{ $row['end'] }}</td>
                            <td>{{ $row['products'] }}</td>
                            <td>{{ $row['orders'] }}</td>
                            <td class="bo-vendor-promotions__strong">{{ $row['sales'] }}</td>
                            <td><span class="bo-status__pill bo-status-pill--{{ $row['status'][0] }}">{{ $row['status'][1] }}</span></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <div class="bo-vendor-promotions__footer">{{ translate('Campaigns: :campaigns · products enrolled: :products', ['campaigns' => count($campaigns['rows']), 'products' => $campaigns['products']]) }}</div>
        @else
            <div class="bo-empty">{{ translate('You have not joined a wholesale campaign yet') }}</div>
        @endif
    </div>
</div>
