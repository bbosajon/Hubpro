@extends('admin-views.analytics.layout')

@section('title', $tabTitle)

@section('analytics-body')
    <div class="bo-disbursement {{ $recipient ? 'bo-disbursement--recipient' : '' }}">
        <div class="bo-section-label mb-1">{{ translate('Disbursement summary') }}</div>
        <div class="bo-section-caption">{{ translate('Payout requests raised in the selected dates') }}</div>
        <div class="bo-kpis bo-kpis--3-joined bo-disb-summary mb-3">
            @foreach($summary as $card)
                <div class="bo-kpi bo-disb-summary__card--{{ $card['tone'] }}">
                    <div class="bo-kpi__label">{{ $card['label'] }}</div>
                    <div class="bo-kpi__value bo-text-{{ $card['tone'] }}" title="{{ $card['full_value'] }}">{{ $card['value'] }}</div>
                    @if($card['growth'])
                        <div class="bo-kpi__compare">@include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])<span>{{ translate('Vs previous period') }}</span></div>
                    @endif
                    @isset($card['caption'])
                        <div class="bo-disb-summary__caption">{{ $card['caption'] }}</div>
                    @endisset
                    @isset($card['bar'])
                        <div class="bo-bar__track bo-disb-summary__track"><div class="bo-bar__fill bo-bar__fill--{{ $card['tone'] }}" style="width: {{ $card['bar'] }}%"></div></div>
                    @endisset
                    <div class="bo-disb-summary__note" @isset($card['note_title']) title="{{ $card['note_title'] }}" @endisset>{{ $card['note'] }}</div>
                </div>
            @endforeach
        </div>
        <div class="bo-disb-balances mb-3">
            @foreach($strip as $card)
                <div class="bo-disb-balance">
                    <div class="bo-disb-balance__title">{{ $card['title'] }}</div>
                    <div class="bo-disb-balance__row">
                        <span class="bo-attention__label">{{ translate('Payout request pending') }}</span>
                        <span class="bo-attention__count bo-negative">{{ $card['pending'] }}</span>
                    </div>
                    <div class="bo-disb-balance__row">
                        <span class="bo-attention__label">{{ translate('Withdrawable balance') }}</span>
                        <span class="bo-attention__count">{{ $card['balance'] }}</span>
                    </div>
                    <div class="bo-kpi__note">{{ translate('All time, ignores your dates') }}</div>
                </div>
                <div class="bo-card bo-disb-receivable">
                    <div class="bo-kpi__label">{{ $card['receivable']['label'] }}</div>
                    <div class="bo-kpi__value" title="{{ $card['receivable']['full_value'] }}">{{ $card['receivable']['value'] }}</div>
                    <div class="bo-kpi__note">{{ translate('All time, ignores your dates') }}</div>
                    @isset($card['receivable']['received'])
                        <div class="bo-disb-receivable__split">
                            <div>
                                <div class="bo-disb-receivable__amount bo-text-good" title="{{ $card['receivable']['full_received'] }}">{{ $card['receivable']['received'] }}</div>
                                <div class="bo-disb-receivable__caption bo-text-good">{{ translate('Received') }}</div>
                            </div>
                            <div>
                                <div class="bo-disb-receivable__amount bo-text-amber" title="{{ $card['receivable']['full_remaining'] }}">{{ $card['receivable']['remaining'] }}</div>
                                <div class="bo-disb-receivable__caption bo-text-amber">{{ translate('Remaining') }}</div>
                            </div>
                        </div>
                    @endisset
                </div>
            @endforeach
        </div>
        <div class="bo-panel bo-disb-mix mb-4">
            <div class="bo-section-label">{{ translate('Disbursement status mix') }}</div>
            <div class="bo-split">
                @foreach($statuses['items'] as $item)
                    @if($item['share'] > 0)
                        <div class="bo-split__part bo-split__part--{{ $item['key'] }}" style="width: {{ $item['share'] }}%" title="{{ $item['label'] }} {{ $item['share'] }}%">{{ $item['share'] }}%</div>
                    @endif
                @endforeach
            </div>
            <div class="bo-disb-mix__legend">
                @foreach($statuses['items'] as $item)
                    <span><span class="bo-dot bo-dot--{{ $item['key'] }}"></span>{{ $item['label'] }}: {{ $item['full_value'] }} ({{ $item['share'] }}%)</span>
                @endforeach
                <strong class="bo-disb-mix__total">{{ translate('Total requested') }} {{ $statuses['full_requested_value'] }}</strong>
            </div>
        </div>
        <div class="bo-card bo-trend">
            <div class="bo-panel__head mb-0">
                <div>
                    <div class="bo-section-label mb-1">{{ translate('Disbursement trend') }}</div>
                    <div class="bo-section-caption mb-0 mt-0">{{ translate('Disbursed and pending amounts over time') }}</div>
                </div>
                @if($filters['has_interval_choice'])
                    <div class="bo-segmented" role="group" aria-label="{{ translate('Interval') }}">
                        @foreach($filters['intervals'] as $value => $label)
                            <button type="button" class="{{ $filters['interval'] === $value ? 'active' : '' }}" data-report-interval-button="{{ $value }}">{{ $label }}</button>
                        @endforeach
                    </div>
                @endif
            </div>
            <div id="disbursement-trend-chart" class="bo-trend__chart mt-3" data-report-chart="{{ json_encode($trend) }}"></div>
        </div>
        @if($recipients)
            <div class="bo-section-label mb-1">{{ translate('Disbursement by recipient') }}</div>
            <div class="bo-section-caption">{{ translate('Distribution across recipient types, this period against the previous period') }}</div>
            <div class="bo-disb-recipients mb-4">
                <div class="bo-panel bo-disb-top">
                    <div class="bo-kpi__label">{{ translate('Top recipient type') }}</div>
                    @if($recipients['top'])
                        <div class="bo-disb-top__type">{{ $recipients['top']['label'] }}</div>
                        <div class="bo-kpi__value bo-disb-top__value" title="{{ $recipients['top']['full_value'] }}">{{ $recipients['top']['value'] }}</div>
                        <div class="bo-kpi__compare bo-disb-top__compare">@include('admin-views.analytics.partials._growth-badge', ['growth' => $recipients['top']['growth']])<span title="{{ $recipients['top']['full_previous'] }}">{{ translate('Prev. period') }} {{ $recipients['top']['previous'] }}</span></div>
                        <div class="bo-disb-top__split">
                            <div><span>{{ translate('Share of total') }}</span><strong class="bo-disb-top__share">{{ $recipients['top']['share'] }}%</strong></div>
                            <div><span>{{ translate('Recipient types') }}</span><strong>{{ count($recipients['rows']) }}</strong></div>
                        </div>
                    @else
                        @include('admin-views.analytics.partials._empty-list', ['message' => translate('No payouts in this period')])
                    @endif
                </div>
                <div class="bo-panel bo-disb-compare">
                    <h3 class="bo-panel__title">{{ translate('Disbursement by recipient, this period against the previous period') }}</h3>
                    <div class="bo-disb-compare__rows">
                        @foreach($recipients['rows'] as $row)
                            <div class="bo-disb-compare__group">
                                <div class="bo-bar__row">
                                    <span class="bo-bar__name"><span class="bo-dot bo-dot--{{ $row['key'] }}"></span><span class="bo-disb-compare__name">{{ $row['label'] }}</span> <span class="bo-disb-compare__share">{{ $row['share'] }}%</span></span>
                                    @include('admin-views.analytics.partials._growth-badge', ['growth' => $row['growth']])
                                </div>
                                <div class="bo-compare-row"><span>{{ translate('This') }}</span><span class="bo-bar__track"><span class="bo-bar__fill bo-bar__fill--{{ $row['key'] }} d-block" style="width: {{ $row['bar'] }}%"></span></span><strong title="{{ $row['full_value'] }}">{{ $row['value'] }}</strong></div>
                                <div class="bo-compare-row bo-compare-row--previous"><span>{{ translate('Prev.') }}</span><span class="bo-bar__track"><span class="bo-bar__fill bo-bar__fill--muted d-block" style="width: {{ $row['previous_bar'] }}%"></span></span><span title="{{ $row['full_previous'] }}">{{ $row['previous'] }}</span></div>
                            </div>
                        @endforeach
                    </div>
                    <div class="bo-disb-compare__footer"><span>{{ translate('Total disbursement volume') }}</span><strong title="{{ $recipients['full_total'] }}">{{ $recipients['total'] }}</strong></div>
                </div>
            </div>
        @endif
        <div class="bo-section-label mb-1">{{ translate('Disbursement status') }}</div>
        <div class="bo-section-caption">{{ translate('Status distribution, this period against the previous period') }}</div>
        <div class="bo-kpis bo-kpis--3 bo-disb-status mb-4">
            @foreach($statuses['items'] as $item)
                <div class="bo-kpi bo-disb-status__card bo-disb-status__card--{{ $item['key'] }}">
                    <div class="bo-disb-status__head"><span class="bo-kpi__label"><span class="bo-dot bo-dot--{{ $item['key'] }}"></span>{{ $item['label'] }}</span>@include('admin-views.analytics.partials._growth-badge', ['growth' => $item['growth']])</div>
                    <div class="bo-kpi__value bo-text-{{ $item['tone'] }}" title="{{ $item['full_value'] }}">{{ $item['value'] }}</div>
                    <div class="bo-disb-status__note">{{ translate(':percent% of all requests', ['percent' => $item['share']]) }}</div>
                    <div class="bo-disb-status__rows">
                        <div><span>{{ translate('This period') }}</span><strong class="bo-text-{{ $item['tone'] }}" title="{{ $item['full_value'] }}">{{ $item['value'] }}</strong></div>
                        <div><span>{{ translate('Prev. period') }}</span><span class="bo-disb-status__previous" title="{{ $item['full_previous'] }}">{{ $item['previous'] }}</span></div>
                    </div>
                    <div class="bo-disb-status__track"><span class="d-block" style="width: {{ $item['share'] }}%"></span></div>
                </div>
            @endforeach
        </div>
        <div class="bo-panel bo-disb-details">
            <div class="bo-panel__head">
                <div>
                    <div class="bo-section-label mb-1">{{ translate('Disbursement details') }}</div>
                    <div class="bo-section-caption mb-0 mt-0">{{ (isSingularCount(number_format($requests->total())) ? translate(':count record', ['count' => number_format($requests->total())]) : translate(':count records', ['count' => number_format($requests->total())])) }}</div>
                </div>
                <div class="d-flex gap-2">
                    <form method="GET" action="{{ $filterUrl }}" class="bo-search">
                        @foreach($searchQuery as $key => $value)
                            <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                        @endforeach
                        <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="{{ translate('Search by request ID or name') }}" aria-label="{{ translate('Search by request ID or name') }}">
                    </form>
                    <a href="{{ $exportUrl }}" class="btn bo-btn-outline"><i class="fi fi-rr-download"></i> {{ translate('Export') }}</a>
                </div>
            </div>
            @if(count($requestRows))
                <div class="bo-table-wrap">
                    <table class="bo-table">
                        <thead>
                        <tr>
                            @if($recipient)
                                <th>{{ translate('SL') }}</th>
                            @endif
                            <th>{{ translate('Disbursement ID') }}</th>
                            <th>{{ translate('Recipient') }}</th>
                            <th>{{ translate('Type') }}</th>
                            <th class="text-end">{{ translate('Amount') }}</th>
                            <th>{{ translate('Date') }}</th>
                            <th>{{ translate('Status') }}</th>
                            <th class="text-end">{{ translate('Action') }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($requestRows as $row)
                            <tr>
                                @if($recipient)
                                    <td class="bo-disb-details__sl">{{ $requests->firstItem() + $loop->index }}</td>
                                @endif
                                <td class="bo-disb-details__id">{{ $row['id'] }}</td>
                                <td class="bo-disb-details__recipient">{{ $row['recipient'] }}</td>
                                <td><span class="bo-owner-badge {{ $row['is_vendor'] ? '' : 'bo-owner-badge--inhouse' }}">{{ $row['type'] }}</span></td>
                                <td class="text-end bo-disb-details__amount">{{ $row['amount'] }}</td>
                                <td class="bo-disb-details__date">{{ $row['date'] }}</td>
                                <td><span class="bo-status__pill bo-status-pill--{{ $row['status'][0] }}">{{ $row['status'][1] }}</span></td>
                                <td class="text-end">@if($row['url'])<a href="{{ $row['url'] }}" class="bo-section-link bo-disb-details__inspect">{{ translate('Inspect') }} <i class="fi fi-rr-angle-small-right"></i></a>@endif</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="bo-table-footer">
                    <span>{{ (isSingularCount($requests->total()) ? translate(':from–:to of :total record', ['from' => $requests->firstItem(), 'to' => $requests->lastItem(), 'total' => $requests->total()]) : translate(':from–:to of :total records', ['from' => $requests->firstItem(), 'to' => $requests->lastItem(), 'total' => $requests->total()])) }}</span>
                    {{ $requests->links() }}
                </div>
            @else
                @include('admin-views.analytics.partials._empty-list', ['message' => $emptyMessage])
            @endif
        </div>
    </div>
@endsection
