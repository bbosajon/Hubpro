@extends('admin-views.analytics.layout')

@section('title', translate('Promotional Deals'))

@section('analytics-body')
    <div class="bo-section-label mb-1">{{ translate('Deal performance') }}</div>
    <div class="bo-section-caption">{{ translate('Promotional deal activity and recorded transactional associations') }}</div>
    <div class="row bo-row-gap">
        <div class="{{ $campaigns ? 'col-lg-7' : 'col-12' }}">
            <div class="bo-panel">
                <div class="bo-panel__head">
                    <div>
                        <h3 class="bo-panel__title mb-1">{{ translate('Promotional deal performance') }}</h3>
                        <div class="bo-bar__meta">{{ translate('Deals → linked orders → associated sales') }}</div>
                    </div>
                    <a href="{{ route('admin.analytics.marketing-overview', request()->only(['period', 'from', 'to', 'business_module', 'scope'])) }}" class="bo-section-link">{{ translate('Marketing overview') }} <i class="fi fi-rr-arrow-small-right"></i></a>
                </div>
                <div class="bo-deal-totals">
                    <div class="bo-deal-metric"><div class="bo-deal-metric__label">{{ translate('Promotional orders') }}</div><div class="bo-deal-metric__value bo-deal-tone--amber" title="{{ $overall['full_orders'] }}">{{ $overall['orders'] }}</div></div>
                    <div class="bo-deal-metric"><div class="bo-deal-metric__label">{{ translate('Promotional sales') }}</div><div class="bo-deal-metric__value bo-deal-tone--good" title="{{ $overall['full_sales'] }}">{{ $overall['sales'] }}</div></div>
                </div>
                <div class="bo-deal-types">
                    @foreach($overall['types'] as $type)
                        <div class="bo-deal-type">
                            <div class="bo-deal-type__row">
                                <span class="bo-deal-type__name">{{ $type['label'] }}</span>
                                <span class="bo-deal-type__stats"><span>{{ $type['uses'] }}</span><span>{{ $type['orders'] }}</span><span class="bo-deal-type__amount" title="{{ $type['full_sales'] }}">{{ $type['sales'] }}</span><span class="bo-deal-type__share">{{ $type['share'] }}</span></span>
                            </div>
                            <div class="bo-bar__track bo-deal-type__track"><div class="bo-bar__fill bo-bar__fill--{{ $type['tone'] }}" style="width: {{ $type['bar'] }}%"></div></div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
        @if($campaigns)
            <div class="col-lg-5">
                <div class="bo-panel bo-deal-campaign">
                    <div class="bo-deal-campaign__title">{{ translate('Wholesale campaign performance') }}</div>
                    <div class="bo-deal-campaign__caption">{{ translate('Wholesale campaign records kept separate from promotional deals') }}</div>
                    <div class="bo-bar__track bo-deal-campaign__track"><div class="bo-bar__fill bo-deal-campaign__fill" style="width: {{ $campaigns['active_share'] }}%"></div></div>
                    <div class="bo-deal-campaign__states">
                        <div><div class="bo-deal-campaign__label"><span class="bo-deal-campaign__dot bo-deal-campaign__dot--active"></span>{{ translate('Active') }}</div><strong class="bo-deal-campaign__count">{{ $campaigns['active'] }}</strong></div>
                        <div><div class="bo-deal-campaign__label"><span class="bo-deal-campaign__dot bo-deal-campaign__dot--scheduled"></span>{{ translate('Scheduled') }}</div><strong class="bo-deal-campaign__count">{{ $campaigns['scheduled'] }}</strong></div>
                        <div><div class="bo-deal-campaign__label"><span class="bo-deal-campaign__dot"></span>{{ translate('Completed') }}</div><strong class="bo-deal-campaign__count">{{ $campaigns['completed'] }}</strong></div>
                    </div>
                    <div class="bo-deal-campaign__totals">
                        <div><div class="bo-deal-campaign__label">{{ translate('Orders') }}</div><strong class="bo-deal-campaign__total bo-deal-tone--amber">{{ $campaigns['orders'] }}</strong></div>
                        <div><div class="bo-deal-campaign__label">{{ translate('Sales') }}</div><strong class="bo-deal-campaign__total bo-deal-tone--good" title="{{ $campaigns['full_sales'] }}">{{ $campaigns['sales'] }}</strong></div>
                    </div>
                    <div class="bo-deal-campaign__note">{{ translate('Orders and sales count only order lines saved with a campaign') }}</div>
                </div>
            </div>
        @endif
    </div>
    <div class="bo-section-label mb-1">{{ translate('Flash sale') }}</div>
    <div class="bo-section-caption">{{ translate('Order activity, and sales associated with flash sale records') }}</div>
    <div class="row bo-row-gap">
        <div class="col-lg-5">
            <div class="bo-panel bo-deal-flash">
                <h3 class="bo-panel__title bo-deal-flash__title">{{ translate('Flash sale performance') }}</h3>
                <div class="bo-deal-metrics">
                    <div class="bo-deal-metric"><div class="bo-deal-metric__label">{{ translate('Orders') }}</div><div class="bo-deal-metric__value bo-deal-tone--amber">{{ $flash['orders'] }}</div></div>
                    <div class="bo-deal-metric"><div class="bo-deal-metric__label">{{ translate('Sales') }}</div><div class="bo-deal-metric__value bo-deal-tone--good" title="{{ $flash['full_sales'] }}">{{ $flash['sales'] }}</div></div>
                </div>
            </div>
        </div>
        <div class="col-lg-7">
            <div class="bo-panel">
                <div class="bo-panel__head bo-deal-chart-head">
                    <h3 class="bo-panel__title mb-0">{{ translate('Order pattern') }}</h3>
                    @include('admin-views.analytics.partials._interval-buttons', ['filters' => $filters])
                </div>
                <div id="flash-sale-chart" data-report-chart="{{ json_encode($flash['chart'] + ['height' => 180]) }}"></div>
            </div>
        </div>
    </div>
    <div class="bo-section-label mb-1">{{ translate('Deal of the day') }}</div>
    <div class="bo-section-caption">{{ translate('Recorded daily deal with linked order and sales activity') }}</div>
    <div class="bo-panel bo-deal-daily mb-4">
        <div class="bo-deal-daily__flow">
            <div class="bo-deal-daily__title">{{ translate('Daily deal flow') }}</div>
            <div class="bo-deal-daily__row"><span>{{ translate('Linked orders') }}</span><strong class="bo-deal-tone--amber">{{ $dealOfDay['orders'] }}</strong></div>
            <div class="bo-deal-daily__row"><span>{{ translate('Associated sales') }}</span><strong class="bo-deal-tone--good" title="{{ $dealOfDay['full_sales'] }}">{{ $dealOfDay['sales'] }}</strong></div>
        </div>
        <div class="bo-deal-daily__chart">
            <div class="bo-panel__head bo-deal-chart-head">
                <h3 class="bo-panel__title mb-0">{{ translate('Order activity by period group') }}</h3>
                @include('admin-views.analytics.partials._interval-buttons', ['filters' => $filters])
            </div>
            <div id="deal-of-day-chart" data-report-chart="{{ json_encode($dealOfDay['chart'] + ['height' => 172]) }}"></div>
        </div>
    </div>
    <div class="bo-section-label mb-1">{{ translate('Clearance sale') }}</div>
    <div class="bo-section-caption">{{ translate('Usage, orders, and sales associated with clearance deal records') }}</div>
    <div class="bo-panel mb-4">
        <div class="row align-items-center">
            <div class="col-lg-5">
                <h3 class="bo-panel__title">{{ translate('Clearance performance') }}</h3>
                <div class="bo-deal-metrics">
                    <div class="bo-deal-metric"><div class="bo-deal-metric__label">{{ translate('Orders') }}</div><div class="bo-deal-metric__value bo-deal-tone--amber">{{ $clearance['orders'] }}</div></div>
                    <div class="bo-deal-metric"><div class="bo-deal-metric__label">{{ translate('Sales') }}</div><div class="bo-deal-metric__value bo-deal-tone--good" title="{{ $clearance['full_sales'] }}">{{ $clearance['sales'] }}</div></div>
                </div>
            </div>
            <div class="col-lg-7 bo-deal-clearance">
                @forelse($clearance['products'] as $product)
                    <div class="bo-deal-clearance__row">
                        <span class="bo-deal-clearance__name">{{ $product['name'] }}</span>
                        <span class="bo-bar__track"><span class="bo-bar__fill bo-deal-clearance__fill d-block" style="width: {{ $product['bar'] }}%"></span></span>
                        <span class="bo-deal-clearance__share">{{ $product['share'] }}</span>
                        <strong class="bo-deal-clearance__amount" title="{{ $product['full_sales'] }}">{{ $product['sales'] }}</strong>
                    </div>
                @empty
                    <div class="bo-empty">{{ translate('No clearance sales in this period') }}</div>
                @endforelse
            </div>
        </div>
    </div>
    <div class="bo-panel">
        <div class="bo-panel__head">
            <div>
                <div class="bo-section-label mb-1">{{ translate('Deal details') }}</div>
                <div class="bo-section-caption mb-0 mt-0">{{ translate('Detailed promotional deal records') }} · {{ (isSingularCount(number_format($deals->total())) ? translate(':count record', ['count' => number_format($deals->total())]) : translate(':count records', ['count' => number_format($deals->total())])) }}</div>
            </div>
            <div class="d-flex gap-2">
                <form method="GET" action="{{ $filterUrl }}" class="bo-search">
                    @foreach(request()->except(['search', 'page']) as $key => $value)
                        <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                    @endforeach
                    <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="{{ translate('Search records') }}" aria-label="{{ translate('Search records') }}">
                </form>
                <a href="{{ $exportUrl }}" class="btn bo-btn-outline"><i class="fi fi-rr-download"></i> {{ translate('Export') }}</a>
            </div>
        </div>
        @if($deals->count())
            <div class="bo-table-wrap">
                <table class="bo-table">
                    <thead>
                    <tr>
                        <th>{{ translate('Deal') }}</th>
                        <th>{{ translate('Deal type') }}</th>
                        <th>{{ translate('Products') }}</th>
                        <th class="text-end">{{ translate('Orders') }}</th>
                        <th class="text-end">{{ translate('Units') }}</th>
                        <th class="text-end">{{ translate('Customers') }}</th>
                        <th class="text-end">{{ translate('Discount') }}</th>
                        <th class="text-end">{{ translate('Sales') }}</th>
                        <th class="text-end">{{ translate('Sales per discount dollar') }}</th>
                        <th>{{ translate('Status') }}</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($deals as $row)
                        <tr>
                            <td class="font-weight-bold">{{ $row['title'] }}</td>
                            <td><span class="bo-status__pill bo-deal-pill--{{ $row['type'] }}">{{ $row['type_label'] }}</span></td>
                            <td class="bo-bar__meta">{{ $row['products'] }}</td>
                            <td class="text-end">{{ $row['orders'] }}</td>
                            <td class="text-end">{{ $row['units'] }}</td>
                            <td class="text-end">{{ $row['customers'] }}</td>
                            <td class="text-end">{{ $row['discount'] }}</td>
                            <td class="text-end font-weight-bold">{{ $row['sales'] }}</td>
                            <td class="text-end">{{ $row['sales_per_discount'] }}</td>
                            <td><span class="bo-status__pill bo-status-pill--{{ $row['status'][0] }}">{{ $row['status'][1] }}</span></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <div class="bo-table-footer">
                <span>{{ (isSingularCount($deals->total()) ? translate(':from–:to of :total record', ['from' => $deals->firstItem(), 'to' => $deals->lastItem(), 'total' => $deals->total()]) : translate(':from–:to of :total records', ['from' => $deals->firstItem(), 'to' => $deals->lastItem(), 'total' => $deals->total()])) }}</span>
                {{ $deals->links() }}
            </div>
        @else
            @include('admin-views.analytics.partials._empty-list', ['message' => translate('No deals ran in this period')])
        @endif
    </div>
@endsection
