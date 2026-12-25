@extends('admin-views.analytics.layout')

@section('title', translate('Tax Overview'))

@section('analytics-body')
    <div class="bo-tax">
        <div class="bo-section-label mb-1">{{ translate('Tax summary') }}</div>
        <div class="bo-section-caption">{{ translate('Tax collected on delivered orders') }}</div>
        <div class="bo-kpis {{ count($summary) === 3 ? 'bo-kpis--3' : 'bo-kpis--4' }}">
            @foreach($summary as $card)
                <div class="bo-kpi">
                    <div class="bo-kpi__label">{{ $card['label'] }}</div>
                    <div class="bo-kpi__value bo-text-{{ $card['tone'] }}" title="{{ $card['title'] }}">{{ $card['display'] }}</div>
                    <div class="bo-kpi__compare">@include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])<span>{{ $comparedRange }}</span></div>
                    <div class="bo-kpi__note">{{ $card['note'] }}</div>
                </div>
            @endforeach
        </div>
        @if($moduleTax)
        <div class="bo-section-label mb-1">{{ translate('Tax by module') }}</div>
        <div class="bo-section-caption">{{ translate('Where tax is generated across the marketplace') }}</div>
        <div class="row bo-row-gap">
            <div class="col-12">
                <div class="bo-panel">
                    <h3 class="bo-panel__title">{{ translate('Tax by module') }}</h3>
                    <div class="bo-tax-bars bo-tax-bars--module">
                        @foreach($moduleTax['rows'] as $row)
                            <div class="bo-tax-bars__item">
                                <div class="bo-bar__row">
                                    <span class="bo-bar__name text-capitalize">{{ $row['label'] }}</span>
                                    <span class="bo-tax-bars__values"><span class="bo-bar__meta">{{ $row['share'] }}%</span>@include('admin-views.analytics.partials._growth-badge', ['growth' => $row['growth']])<span class="bo-bar__amount" title="{{ $row['full_value'] }}">{{ $row['value'] }}</span></span>
                                </div>
                                <div class="bo-bar__track bo-bar__track--thick"><div class="bo-bar__fill bo-bar__fill--{{ $row['key'] }}" style="width: {{ $row['share'] }}%"></div></div>
                            </div>
                        @endforeach
                    </div>
                    <div class="bo-tax-footer">
                        <span>@if($customerTax['available']){{ translate('Customer tax applies to auction only') }}@endif</span>
                        <strong class="bo-tax-footer__total" title="{{ $moduleTax['full_total'] }}">{{ translate('Total') }} {{ $moduleTax['total'] }}</strong>
                    </div>
                </div>
            </div>
        </div>
        @endif
        <div class="bo-card bo-trend">
            <div class="bo-panel__head mb-0">
                <div>
                    <div class="bo-section-label mb-1">{{ translate('Tax trend') }}</div>
                    <div class="bo-section-caption mb-0 mt-0">{{ translate('Admin and vendor tax collected over time') }}</div>
                </div>
                <div class="d-flex flex-wrap gap-2 align-items-center">
                    <div class="bo-tabs" role="tablist" aria-label="{{ translate('Payer') }}">
                        @foreach($trend['tabs'] as $key => $label)
                            <button type="button" role="tab" class="bo-tab {{ $key === $trend['tab'] ? 'active' : '' }}" data-chart-tab="{{ $key }}" data-chart-target="tax-trend-chart" aria-selected="{{ $key === $trend['tab'] ? 'true' : 'false' }}">{{ $label }}</button>
                        @endforeach
                    </div>
                    @if($filters['has_interval_choice'])
                        <div class="bo-segmented" role="group" aria-label="{{ translate('Interval') }}">
                            @foreach($filters['intervals'] as $value => $label)
                                <button type="button" class="{{ $filters['interval'] === $value ? 'active' : '' }}" data-report-interval-button="{{ $value }}">{{ $label }}</button>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
            <div class="bo-trend__legend mt-2">
                <span class="bo-legend bo-legend--current">{{ $filters['current_label'] }}</span>
            </div>
            <div id="tax-trend-chart" class="bo-trend__chart mt-3" data-report-chart="{{ json_encode($trend) }}"></div>
        </div>
        <div class="bo-section-label mb-1">{{ translate('Tax analysis') }}</div>
        <div class="bo-section-caption">{{ translate('Tax by owner, module and store') }}</div>
        <div class="row bo-row-gap">
            <div class="col-lg-6">
                <div class="bo-panel">
                    <h3 class="bo-panel__title">{{ translate('Admin tax analysis') }}</h3>
                    <div class="bo-tax-panel__caption">{{ translate('Admin tax across modules') }}</div>
                    <div class="bo-tax-bars bo-tax-bars--compact">
                        @foreach($adminAnalysis['rows'] as $row)
                            <div class="bo-tax-bars__item">
                                <div class="bo-bar__row"><span class="bo-bar__name text-capitalize">{{ $row['label'] }}</span><span class="bo-tax-bars__values"><span class="bo-bar__meta">{{ $row['share'] }}%</span><span class="bo-bar__amount" title="{{ $row['full_value'] }}">{{ $row['value'] }}</span></span></div>
                                <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--{{ $row['key'] }}" style="width: {{ $row['share'] }}%"></div></div>
                            </div>
                        @endforeach
                    </div>
                    <div class="bo-tax-footer"><span>{{ translate('Total admin tax') }}</span><strong class="bo-tax-footer__total bo-text-violet">{{ $adminAnalysis['total'] }}</strong></div>
                </div>
            </div>
            <div class="col-lg-6">
                <div class="bo-panel">
                    <h3 class="bo-panel__title">{{ translate('Vendor tax analysis') }}</h3>
                    <div class="bo-tax-panel__caption">{{ translate('Tax by vendor store. In-house tax is in Admin tax analysis') }}</div>
                    <div class="bo-tax-bars bo-tax-bars--compact">
                        @forelse($vendorAnalysis['rows'] as $index => $row)
                            <div class="bo-tax-bars__item bo-tax-rank">
                                <span class="bo-tax-rank__number">{{ $index + 1 }}</span>
                                <div class="bo-tax-rank__body">
                                    <div class="bo-bar__row"><span class="bo-bar__name">{{ $row['label'] }}</span><span class="bo-tax-bars__values"><span class="bo-bar__meta">{{ $row['share'] }}%</span>@include('admin-views.analytics.partials._growth-badge', ['growth' => $row['growth']])<span class="bo-bar__amount" title="{{ $row['full_value'] }}">{{ $row['value'] }}</span></span></div>
                                    <div class="bo-bar__track"><div class="bo-bar__fill" style="width: {{ $row['share'] }}%"></div></div>
                                </div>
                            </div>
                        @empty
                            <div class="bo-empty">{{ translate('No tax collected in this period') }}</div>
                        @endforelse
                    </div>
                    <div class="bo-tax-footer"><span>{{ translate('Total store tax') }}</span><strong class="bo-tax-footer__total bo-text-blue">{{ $vendorAnalysis['total'] }}</strong></div>
                </div>
            </div>
        </div>
        @if($customerTax['available'])
            <div class="bo-panel bo-tax-customer">
                <div>
                    <h3 class="bo-panel__title">{{ translate('Customer tax analysis') }}</h3>
                    <div class="bo-tax-customer__caption">{{ translate('Customer tax applies to auction only') }}</div>
                </div>
                <div class="bo-tax-customer__stats">
                    <div class="bo-tax-customer__stat"><div class="bo-tax-customer__label">{{ translate('Customer tax') }}</div><strong class="bo-tax-customer__value bo-text-amber" title="{{ $customerTax['full_value'] }}">{{ $customerTax['value'] }}</strong></div>
                    <div class="bo-tax-customer__stat"><div class="bo-tax-customer__label">{{ translate('Share of total') }}</div><strong class="bo-tax-customer__value">{{ $customerTax['share'] }}%</strong></div>
                    <div class="bo-tax-customer__stat"><div class="bo-tax-customer__label">{{ $comparedRange }}</div>@include('admin-views.analytics.partials._growth-badge', ['growth' => $customerTax['growth']])</div>
                    <div class="bo-tax-customer__stat"><div class="bo-tax-customer__label">{{ translate('Module') }}</div><span class="bo-tax-module-pill">{{ $customerTax['module'] }}</span></div>
                </div>
            </div>
        @endif
    </div>
@endsection
