<div class="bo-panel bo-vendor-promotions__usage">
    <h3 class="bo-vendor-promotions__usage-title">{{ translate('Coupon orders by code') }}</h3>
    @forelse($couponBars as $row)
        <div class="bo-vendor-promotions__usage-row">
            <div class="bo-bar__row"><span class="bo-bar__name">{{ $row['code'] }}</span><span class="bo-bar__amount">{{ $row['orders'] }}</span></div>
            <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--{{ $row['tone'] }}" style="width: {{ $row['bar'] }}%"></div></div>
        </div>
    @empty
        <div class="bo-empty">{{ translate('No coupon was used on your orders in this period') }}</div>
    @endforelse
</div>
<div class="bo-vendor-promotions__section">
    <div class="bo-vendor-promotions__head">
        <div>
            <h3 class="bo-vendor-promotions__title">{{ translate('My coupons') }}</h3>
            <div class="bo-vendor-promotions__caption">{{ translate('Coupons you created; one use is one order') }} · {{ translate('Usage in the selected dates') }}</div>
        </div>
        <form method="GET" action="{{ $filterUrl }}" class="bo-search">
            <input type="hidden" name="period" value="{{ $filters['period'] }}">
            <input type="hidden" name="from" value="{{ $filters['from'] }}">
            <input type="hidden" name="to" value="{{ $filters['to'] }}">
            <input type="hidden" name="business_module" value="{{ $filters['business_module'] }}">
            <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="{{ translate('Search coupons') }}" aria-label="{{ translate('Search coupons') }}">
        </form>
    </div>
    <div class="bo-vendor-promotions__card">
        @if(count($couponRows))
            <div class="bo-table-wrap">
                <table class="bo-table">
                    <thead>
                    <tr>
                        <th>{{ translate('Code') }}</th>
                        <th>{{ translate('Type') }}</th>
                        <th>{{ translate('Discount') }}</th>
                        <th>{{ translate('Coupon orders') }}</th>
                        <th>{{ translate('Sales') }}</th>
                        <th>{{ translate('Discount given') }}</th>
                        <th>{{ translate('Valid until') }}</th>
                        <th>{{ translate('Status') }}</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($couponRows as $row)
                        <tr>
                            <td><span class="bo-vendor-promotions__link">{{ $row['code'] }}</span><div class="bo-bar__meta">{{ $row['title'] }}</div></td>
                            <td>{{ $row['type'] }}</td>
                            <td>{{ $row['discount'] }}</td>
                            <td>{{ $row['orders'] }}</td>
                            <td class="bo-vendor-promotions__strong">{{ $row['sales'] }}</td>
                            <td class="bo-vendor-promotions__strong bo-text-bad">{{ $row['discount_given'] }}</td>
                            <td class="bo-vendor-promotions__date">{{ $row['valid_until'] }}</td>
                            <td><span class="bo-status__pill bo-status-pill--{{ $row['status'][0] }}">{{ $row['status'][1] }}</span></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <div class="bo-vendor-promotions__footer">
                <span>{{ (isSingularCount($coupons->total()) ? translate(':from–:to of :total record', ['from' => $coupons->firstItem(), 'to' => $coupons->lastItem(), 'total' => $coupons->total()]) : translate(':from–:to of :total records', ['from' => $coupons->firstItem(), 'to' => $coupons->lastItem(), 'total' => $coupons->total()])) }}</span>
                {{ $coupons->links() }}
            </div>
        @else
            @include('admin-views.analytics.partials._empty-list', ['message' => translate('No coupons found')])
        @endif
    </div>
</div>
