@extends('admin-views.analytics.layout')

@section('title', translate('Earnings'))

@section('analytics-body')
    <div class="bo-finance">
    <div class="bo-section-label mb-1">{{ translate('Earnings summary') }}</div>
    <div class="bo-section-caption">{{ translate('This period against the previous period') }}</div>
    <div class="bo-kpis bo-kpis--3 mb-3">
        @foreach($summary as $card)
            <div class="bo-kpi">
                <div class="bo-kpi__label">{{ $card['label'] }}</div>
                <div class="bo-kpi__value" title="{{ $card['title'] }}">{{ $card['value'] }}</div>
                <div class="bo-kpi__compare">@include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])<span>{{ translate('Vs previous period') }}</span></div>
                <div class="bo-bar__track mt-2"><div class="bo-bar__fill bo-bar__fill--{{ $card['tone'] }}" style="width: {{ $card['bar'] }}%"></div></div>
                <div class="bo-bar__meta">{{ $card['note'] }}</div>
            </div>
        @endforeach
    </div>
    <div class="bo-panel bo-finance-breakdown mb-4">
        <div class="bo-section-label">{{ translate('Earnings share breakdown') }}</div>
        <div class="bo-split">
            @if($share['admin'] > 0)<div class="bo-split__part bo-split__part--navy" style="width: {{ $share['admin'] }}%" title="{{ translate('Admin earnings') }} {{ $share['admin'] }}%">{{ $share['admin'] }}%</div>@endif
            @if($share['vendor'] > 0)<div class="bo-split__part bo-split__part--pending" style="width: {{ $share['vendor'] }}%" title="{{ translate('Vendor earnings') }} {{ $share['vendor'] }}%">{{ $share['vendor'] }}%</div>@endif
        </div>
        <div class="bo-finance-breakdown__legend"><span title="{{ $share['admin_title'] }}"><span class="bo-dot bo-dot--navy"></span>{{ translate('Admin share') }}: {{ $share['admin_value'] }} ({{ $share['admin'] }}%)</span><span title="{{ $share['vendor_title'] }}"><span class="bo-dot bo-dot--pending"></span>{{ translate('Vendor share') }}: {{ $share['vendor_value'] }} ({{ $share['vendor'] }}%)</span></div>
    </div>

    @foreach([['title' => translate('Admin earnings'), 'caption' => translate('Admin-retained earnings breakdown'), 'block' => $adminBlock, 'card' => translate('Total admin earnings'), 'share_title' => translate('Admin share of total'), 'share_note' => translate('Admin keeps :amount of every :unit earned', ['amount' => $adminBlock['per_unit'], 'unit' => $adminBlock['unit']]), 'list' => translate('Admin earnings breakdown'), 'tone' => 'navy', 'tint' => 'blue'],
              ['title' => translate('Vendor earnings'), 'caption' => translate('Vendor earnings and comparison'), 'block' => $vendorBlock, 'card' => translate('Total vendor earnings'), 'share_title' => translate('Vendor share of total'), 'share_note' => translate('Vendors earn :amount of every :unit earned', ['amount' => $vendorBlock['per_unit'], 'unit' => $vendorBlock['unit']]), 'list' => translate('Vendor earnings comparison, this period against the previous period'), 'tone' => 'amber', 'tint' => 'amber']] as $item)
        <div class="bo-section-label mb-1">{{ $item['title'] }}</div>
        <div class="bo-section-caption">{{ $item['caption'] }}</div>
        <div class="row gx-3 bo-row-gap">
            <div class="col-lg-4">
                <div class="bo-panel">
                    <div class="bo-kpi__label">{{ $item['card'] }}</div>
                    <div class="bo-kpi__value my-2" title="{{ $item['block']['title'] }}">{{ $item['block']['value'] }}</div>
                    <div class="bo-kpi__compare">@include('admin-views.analytics.partials._growth-badge', ['growth' => $item['block']['growth']])<span title="{{ $item['block']['previous_title'] }}">{{ translate('Prev. period') }} {{ $item['block']['previous'] }}</span></div>
                    <div class="bo-callout bo-tint-{{ $item['tint'] }} mt-3">
                        <div class="bo-callout__title bo-text-{{ $item['tint'] }}">{{ $item['share_title'] }}</div>
                        <div class="bo-kpi__value bo-kpi__value--sm bo-text-{{ $item['tint'] }}">{{ $item['block']['share'] }}%</div>
                        <div class="bo-bar__meta">{{ $item['share_note'] }}</div>
                    </div>
                </div>
            </div>
            <div class="col-lg-8">
                <div class="bo-panel">
                    <div class="bo-panel__head"><h3 class="bo-panel__title">{{ $item['list'] }}</h3></div>
                    @forelse($item['block']['rows'] as $row)
                        <div class="mb-3">
                            <div class="bo-bar__row"><span class="bo-bar__name" @if($row['label_title']) title="{{ $row['label_title'] }}" @endif>{{ $row['label'] }}</span><span class="bo-bar__meta">{{ $row['share'] }}%</span><span class="bo-bar__amount" title="{{ $row['title'] }}">{{ $row['value'] }}</span></div>
                            <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--{{ $item['tone'] }}" style="width: {{ $row['share'] }}%"></div></div>
                        </div>
                    @empty
                        <div class="bo-empty">{{ translate('Nothing recorded in this period') }}</div>
                    @endforelse
                </div>
            </div>
        </div>
    @endforeach

    <div class="bo-section-label mb-1">{{ translate('Earnings breakdown') }}</div>
    <div class="bo-section-caption">{{ translate('Earnings contribution by source') }}</div>
    <div class="bo-kpis bo-kpis--3 mb-4">
        @foreach([['title' => translate('By source'), 'rows' => $bySource, 'tone' => 'navy'], ['title' => translate('By module'), 'rows' => $byModule, 'tone' => 'good']] as $block)
            <div class="bo-kpi">
                <h3 class="bo-panel__title mb-2">{{ $block['title'] }}</h3>
                @forelse($block['rows'] as $row)
                    <div class="mb-2">
                        <div class="bo-bar__row"><span class="bo-bar__name">{{ $row['label'] }}</span><span class="bo-bar__meta">{{ $row['share'] }}%</span><span class="bo-bar__amount" title="{{ $row['title'] }}">{{ $row['value'] }}</span></div>
                        <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--{{ $block['tone'] }}" style="width: {{ $row['share'] }}%"></div></div>
                    </div>
                @empty
                    <div class="bo-empty">{{ translate('Nothing recorded in this period') }}</div>
                @endforelse
            </div>
        @endforeach
        <div class="bo-kpi">
            <h3 class="bo-panel__title mb-2">{{ translate('Period comparison') }}</h3>
            <div class="bo-pl">
                <div><span class="bo-bar__meta">{{ $filters['current_label'] }}</span><strong title="{{ $comparison['current_title'] }}">{{ $comparison['current'] }}</strong></div>
                <div><span class="bo-bar__meta">{{ $filters['previous_label'] }}</span><strong title="{{ $comparison['previous_title'] }}">{{ $comparison['previous'] }}</strong></div>
                <div class="bo-pl__total"><span>{{ translate('Total growth') }}</span><span @if($comparison['growth_title']) title="{{ $comparison['growth_title'] }}" @endif>@include('admin-views.analytics.partials._growth-badge', ['growth' => $comparison['growth']])</span></div>
            </div>
        </div>
    </div>

    <div class="bo-card bo-trend">
        <div class="bo-panel__head mb-0">
            <div>
                <h3 class="bo-panel__title">{{ translate('Earnings trend') }}</h3>
                <div class="bo-bar__meta">{{ translate('Earnings movement over time') }}</div>
            </div>
            @if($filters['has_interval_choice'])
                <div class="bo-segmented" role="group" aria-label="{{ translate('Interval') }}">
                    @foreach($filters['intervals'] as $value => $label)
                        <button type="button" class="{{ $filters['interval'] === $value ? 'active' : '' }}" data-report-interval-button="{{ $value }}">{{ $label }}</button>
                    @endforeach
                </div>
            @endif
        </div>
        @if($source !== 'ledger')
            <div class="bo-bar__meta mt-2">{{ translate('Admin earnings in the trend appear once the ledger covers this period.') }}</div>
        @endif
        <div id="earnings-trend-chart" class="bo-trend__chart mt-2" data-report-chart="{{ json_encode($trend) }}"></div>
    </div>

    <div class="bo-panel">
        <div class="bo-panel__head">
            <h3 class="bo-panel__title">{{ translate('Earnings details') }}</h3>
            <form method="GET" action="{{ $filterUrl }}" class="bo-search">
                @foreach(request()->except(['search', 'page']) as $key => $value)
                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                @endforeach
                <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="{{ translate('Search by order or refund ID') }}" aria-label="{{ translate('Search by order or refund ID') }}">
            </form>
        </div>
        <div class="bo-underline-tabs">
            @foreach($scopeTabs as $key => [$label, $url])
                <a href="{{ $url }}" class="{{ $scope === $key ? 'active' : '' }}">{{ $label }}</a>
            @endforeach
        </div>
        @if(count($orderRows))
            <div class="bo-table-wrap">
                <table class="bo-table">
                    <thead>
                    <tr>
                        <th>{{ translate('Date') }}</th>
                        <th>{{ translate('Source') }}</th>
                        <th>{{ translate('Module') }}</th>
                        <th>{{ translate('Type') }}</th>
                        <th class="text-end">{{ translate('Admin') }}</th>
                        <th class="text-end">{{ translate('Vendor') }}</th>
                        <th class="text-end">{{ translate('Total') }}</th>
                        <th>{{ translate('Status') }}</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($orderRows as $row)
                        <tr>
                            <td>{{ $row['date'] }}</td>
                            <td>@if($row['source']['url'])<a href="{{ $row['source']['url'] }}">{{ $row['source']['label'] }}</a>@else{{ $row['source']['label'] }}@endif</td>
                            <td><span class="bo-module-badge bo-module-badge--{{ $row['module'] }}">{{ $row['module_label'] }}</span></td>
                            <td class="bo-bar__meta">{{ $row['type'] }}</td>
                            <td class="text-end">{{ $row['admin'] }}</td>
                            <td class="text-end">{{ $row['vendor'] }}</td>
                            <td class="text-end font-weight-bold">{{ $row['total'] }}</td>
                            <td><span class="bo-status__pill bo-status-pill--{{ $row['status'][0] }}">{{ $row['status'][1] }}</span></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <div class="bo-table-footer">
                <span>{{ (isSingularCount($orders->total()) ? translate(':from–:to of :total entry', ['from' => $orders->firstItem(), 'to' => $orders->lastItem(), 'total' => $orders->total()]) : translate(':from–:to of :total entries', ['from' => $orders->firstItem(), 'to' => $orders->lastItem(), 'total' => $orders->total()])) }}</span>
                {{ $orders->links() }}
            </div>
        @else
            @include('admin-views.analytics.partials._empty-list', ['message' => translate('No earnings in this period')])
        @endif
    </div>
    </div>
@endsection
