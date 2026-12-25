<div class="bo-panel bo-vm-compare">
    <div class="bo-vm-compare__head">
        <div class="bo-section-label mb-0">{{ translate('Module comparison') }}</div>
        <div class="bo-section-caption mb-0">{{ translate('Current period against the previous period') }}</div>
    </div>
    <div class="bo-table-wrap">
        <table class="bo-table">
            <thead>
            <tr>
                <th>{{ translate('Module') }}</th>
                <th class="text-end">{{ translate('Orders / sold') }}</th>
                <th class="text-end">{{ translate('Sales') }}</th>
                <th class="text-end">{{ translate('Commission paid') }}</th>
                <th class="text-end">{{ translate('My earnings') }}</th>
                <th class="text-end">{{ translate('Average order') }}</th>
                <th class="text-end">{{ translate('Returned orders') }}</th>
                <th class="text-end">{{ translate('Return rate') }}</th>
                <th class="text-end">{{ translate('Growth') }}</th>
            </tr>
            </thead>
            <tbody>
            @foreach($comparison['rows'] as $row)
                <tr>
                    <td class="bo-vm-compare__module bo-vm-compare__module--{{ $row['key'] }}">{{ $row['label'] }}</td>
                    <td class="text-end">{{ $row['orders'] }}</td>
                    <td class="text-end bo-vm-compare__money">{{ $row['sales'] }}</td>
                    <td class="text-end bo-vm-compare__money">{{ $row['commission'] }}</td>
                    <td class="text-end bo-vm-compare__money">{{ $row['earnings'] }}</td>
                    <td class="text-end bo-vm-compare__money">{{ $row['average'] }}</td>
                    <td class="text-end">{{ $row['returned'] }}</td>
                    <td class="text-end">{{ $row['return_rate'] }}</td>
                    <td class="text-end">@include('admin-views.analytics.partials._growth-badge', ['growth' => $row['growth']])</td>
                </tr>
            @endforeach
            @if($comparison['count'] > 1)
                <tr class="bo-vm-compare__total">
                    <td>{{ translate('Total') }}</td>
                    <td class="text-end">{{ $comparison['total']['orders'] }}</td>
                    <td class="text-end bo-vm-compare__money">{{ $comparison['total']['sales'] }}</td>
                    <td class="text-end bo-vm-compare__money">{{ $comparison['total']['commission'] }}</td>
                    <td class="text-end bo-vm-compare__money" title="{{ translate('Earnings across modules') }}">{{ $comparison['total']['earnings'] }}</td>
                    <td class="text-end bo-vm-compare__money">{{ $comparison['total']['average'] }}</td>
                    <td class="text-end">{{ $comparison['total']['returned'] }}</td>
                    <td class="text-end">{{ $comparison['total']['return_rate'] }}</td>
                    <td class="text-end">@include('admin-views.analytics.partials._growth-badge', ['growth' => $comparison['total']['growth']])</td>
                </tr>
            @endif
            </tbody>
        </table>
    </div>
    <div class="bo-vm-compare__foot">{{ translate('Modules: :count', ['count' => $comparison['count']]) }} · {{ translate('Return rate is returned orders over delivered and returned orders.') }}@if($hasAuction) · {{ translate('Sales and earnings across modules include auction: winning bids, minus commission for earnings. The total average order is total sales over orders and sold lots.') }}@endif</div>
</div>
