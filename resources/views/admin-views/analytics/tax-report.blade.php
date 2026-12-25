@extends('layouts.admin.app')

@section('title', translate('Generate Tax Report'))
@section('title-suffix', translate('Admin Panel Report'))

@push('css_or_js')
    <link rel="stylesheet" href="{{ dynamicAsset(path: 'public/assets/back-end/css/admin/analytics.css') }}">
@endpush

@section('content')
    <div class="content container-fluid analytics-page bo-tax-report">
        <div class="bo-header">
            <div class="bo-header__title">
                <h1 class="bo-title">{{ $pageTitle }}</h1>
                <p class="bo-subtitle">{{ $pageSubtitle }}</p>
            </div>
        </div>
        @include('admin-views.analytics.partials._view-guideline')

        <form method="GET" action="{{ route('admin.analytics.tax-report') }}" class="bo-card bo-tax-form" data-tax-report-form>
            <div class="bo-pill-tabs" role="tablist">
                @foreach($tabs as $tab)
                    <a href="{{ $tab['url'] }}" class="bo-pill-tabs__item {{ $type === $tab['key'] ? 'active' : '' }}" role="tab" aria-selected="{{ $type === $tab['key'] ? 'true' : 'false' }}">{{ $tab['label'] }}</a>
                @endforeach
            </div>
            <input type="hidden" name="type" value="{{ $type }}">
            <input type="hidden" name="generate" value="1">

            @php($isAdminType = $type === \App\Http\Requests\Admin\Analytics\TaxReportRequest::TYPE_ADMIN)
            <div class="bo-tax-form__columns">
                <div class="bo-tax-form__column">
                    @if($isAdminType)
                        @include('admin-views.analytics.tax-report._date-range')
                    @endif
                    @if($type === \App\Http\Requests\Admin\Analytics\TaxReportRequest::TYPE_VENDOR)
                        <div class="bo-tax-field">
                            <label class="form-label" for="tax-report-shop">{{ translate('Vendor or store') }} <span class="text-danger">*</span></label>
                            <select class="custom-select form-control" name="shop_id" id="tax-report-shop"
                                    data-ajax-url="{{ route('admin.report.shop-option-search') }}"
                                    data-placeholder="{{ translate('Vendor or store') }}">
                                @foreach($shopOptions as $value => $label)
                                    <option value="{{ $value }}" data-pinned-option {{ (string) $form['shop_id'] === (string) $value ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                                @if($selectedShop)
                                    <option value="{{ $selectedShop->id }}" selected>{{ $selectedShop->name }}</option>
                                @endif
                            </select>
                        </div>
                    @endif
                    @if($type === \App\Http\Requests\Admin\Analytics\TaxReportRequest::TYPE_CUSTOMER)
                        <div class="bo-tax-field">
                            <label class="form-label" for="tax-report-customer">{{ translate('Customer') }}</label>
                            <select class="form-select" name="customer_id" id="tax-report-customer">
                                <option value="">{{ translate('All customers') }}</option>
                                @foreach($customerOptions as $value => $label)
                                    <option value="{{ $value }}" {{ (int) $form['customer_id'] === (int) $value ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                </div>
                <div class="bo-tax-form__column">
                    @if($isAdminType)
                        <div class="bo-tax-field">
                            <label class="form-label" for="tax-report-calculate">{{ translate('Calculate tax') }} <span class="text-danger">*</span></label>
                            <select class="form-select" name="calculate_tax_on" id="tax-report-calculate" data-tax-calculate>
                                @foreach($calculateOptions as $value => $label)
                                    <option value="{{ $value }}" {{ $form['calculate_tax_on'] === $value ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="bo-tax-field {{ $form['calculate_tax_on'] === \App\Services\New\TaxReportService::CALCULATE_ON_ALL_SOURCE ? '' : 'd-none' }}" data-tax-calculate-target="{{ \App\Services\New\TaxReportService::CALCULATE_ON_ALL_SOURCE }}">
                            <label class="form-label" for="tax-report-rate">{{ translate('Tax rate') }} <span class="text-danger">*</span></label>
                            <select class="custom-select multiple-select2 form-control" name="tax_rate[]" id="tax-report-rate" multiple data-placeholder="{{ translate('Select tax rate') }}">
                                @foreach($taxOptions as $value => $label)
                                    <option value="{{ $value }}" {{ in_array($value, $form['tax_rate']) ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="bo-tax-field {{ $form['calculate_tax_on'] === \App\Services\New\TaxReportService::CALCULATE_ON_INDIVIDUAL_SOURCE ? '' : 'd-none' }}" data-tax-calculate-target="{{ \App\Services\New\TaxReportService::CALCULATE_ON_INDIVIDUAL_SOURCE }}">
                            <label class="form-label" for="tax-report-commission">{{ translate('Tax on order commission') }} <span class="text-danger">*</span></label>
                            <select class="custom-select multiple-select2 form-control" name="tax_on_order_commission[]" id="tax-report-commission" multiple data-placeholder="{{ translate('Select tax rate') }}">
                                @foreach($taxOptions as $value => $label)
                                    <option value="{{ $value }}" {{ in_array($value, $form['tax_on_order_commission']) ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="bo-tax-field {{ $form['calculate_tax_on'] === \App\Services\New\TaxReportService::CALCULATE_ON_INDIVIDUAL_SOURCE ? '' : 'd-none' }}" data-tax-calculate-target="{{ \App\Services\New\TaxReportService::CALCULATE_ON_INDIVIDUAL_SOURCE }}">
                            <label class="form-label" for="tax-report-delivery">{{ translate('Tax on delivery charge') }} <span class="text-danger">*</span></label>
                            <select class="custom-select multiple-select2 form-control" name="tax_on_delivery_charge_commission[]" id="tax-report-delivery" multiple data-placeholder="{{ translate('Select tax rate') }}">
                                @foreach($taxOptions as $value => $label)
                                    <option value="{{ $value }}" {{ in_array($value, $form['tax_on_delivery_charge_commission']) ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        @if($hasAuctionEntryFee)
                            <div class="bo-tax-field">
                                <label class="form-label" for="tax-report-entry-fee">{{ translate('Tax on auction entry fee') }}</label>
                                <select class="custom-select multiple-select2 form-control" name="tax_on_entry_fee[]" id="tax-report-entry-fee" multiple data-placeholder="{{ translate('Select tax rate') }}">
                                    @foreach($entryFeeTaxOptions as $value => $label)
                                        <option value="{{ $value }}" {{ in_array($value, $form['tax_on_entry_fee']) ? 'selected' : '' }}>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif
                    @else
                        @include('admin-views.analytics.tax-report._date-range')
                    @endif
                </div>
            </div>
            <div class="bo-tax-form__actions">
                @if($type === \App\Http\Requests\Admin\Analytics\TaxReportRequest::TYPE_CUSTOMER)
                    <div class="bo-tax-form__note"><i class="fi fi-rr-info"></i>{{ translate('Customer tax is currently available for auction.') }}</div>
                @endif
                <button type="submit" class="btn bo-btn-dark">{{ translate('Generate tax report') }}</button>
            </div>
        </form>

        @if($result === null)
            <div class="bo-card bo-tax-empty">
                <span class="bo-tax-empty__icon"><i class="fi fi-rr-document"></i></span>
                <h3 class="bo-tax-empty__title">{{ translate('No tax report generated yet') }}</h3>
                <p class="bo-tax-empty__text">{{ translate('Configure the report above and select Generate tax report to view the results') }}</p>
            </div>
        @else
            <div class="bo-section-label mb-1">{{ translate('Generated report summary') }}</div>
            <div class="bo-section-caption">{{ $periodLabel }}</div>
            <div class="bo-kpis bo-kpis--{{ count($result['cards']) }} bo-tax-summary">
                @foreach($result['cards'] as $card)
                    <div class="bo-kpi">
                        <div class="bo-kpi__label">{{ $card['label'] }}</div>
                        <div class="bo-kpi__value" @isset($card['full_value']) title="{{ $card['full_value'] }}" @endisset>{{ $card['value'] }}</div>
                        @isset($card['bar'])
                            <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--{{ $card['tone'] }}" style="width: {{ $card['bar'] }}%"></div></div>
                        @endisset
                    </div>
                @endforeach
            </div>

            <div class="bo-panel bo-tax-result">
                <div class="bo-panel__head">
                    <div>
                        <h3 class="bo-tax-result__title">{{ $result['title'] }}</h3>
                        <div class="bo-tax-result__caption">{{ $result['caption'] }}</div>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        @isset($result['search'])
                            <form action="{{ $result['search']['url'] }}" method="GET" class="bo-search">
                                @foreach($result['search']['hidden'] as $name => $value)
                                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                                @endforeach
                                <input type="search" name="search" value="{{ $result['search']['value'] }}" placeholder="{{ translate('Search by store or tax name') }}" aria-label="{{ translate('Search by store or tax name') }}">
                            </form>
                        @else
                            <div class="bo-search">
                                <input type="search" placeholder="{{ translate('Search records') }}" aria-label="{{ translate('Search records') }}" data-tax-search>
                            </div>
                        @endisset
                        @if($result['export_url'])
                            <a href="{{ $result['export_url'] }}" class="btn bo-btn-outline"><i class="fi fi-rr-download"></i> {{ translate('Export') }}</a>
                        @endif
                    </div>
                </div>
                @if($result['note'])
                    <div class="bo-bar__meta mb-3">{{ $result['note'] }}</div>
                @endif
                <div class="bo-table-wrap">
                    <table class="bo-table">
                        <thead>
                            <tr>
                                @foreach($result['columns'] as $index => $column)
                                    <th class="{{ $index === 0 ? '' : 'text-end' }}">{{ $column }}</th>
                                @endforeach
                                <th class="text-end">{{ translate('Action') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($result['rows'] as $rowIndex => $row)
                                <tr data-tax-row>
                                    @foreach($row['cells'] as $index => $cell)
                                        <td class="{{ $index === 0 ? '' : 'text-end fw-semibold' }}">{{ $cell }}</td>
                                    @endforeach
                                    <td class="text-end text-nowrap bo-tax-result__actions">
                                        @php($rowActions = array_filter(['details' => $row['details_url'] ?? null, 'rates' => $row['breakdown'] !== [], 'export' => $row['export_url']]))
                                        @foreach($rowActions as $action => $value)
                                            @if(! $loop->first)
                                                <span class="bo-bar__meta">•</span>
                                            @endif
                                            @if($action === 'details')
                                                <a href="{{ $value }}" class="bo-link-btn" target="_blank" rel="noopener">{{ translate('View') }}</a>
                                            @elseif($action === 'rates')
                                                <button type="button" class="bo-link-btn" data-tax-breakdown-toggle="tax-breakdown-{{ $rowIndex }}">{{ translate('Rates') }}</button>
                                            @else
                                                <a href="{{ $value }}" class="bo-link-btn">{{ translate('Export') }}</a>
                                            @endif
                                        @endforeach
                                        @if($rowActions === [])
                                            <span class="bo-bar__meta">—</span>
                                        @endif
                                    </td>
                                </tr>
                                @if($row['breakdown'] !== [])
                                    <tr class="d-none bo-tax-breakdown" id="tax-breakdown-{{ $rowIndex }}">
                                        <td colspan="{{ count($result['columns']) + 1 }}">
                                            @foreach($row['breakdown'] as $line)
                                                <div>{{ $line }}</div>
                                            @endforeach
                                        </td>
                                    </tr>
                                @endif
                            @empty
                                <tr>
                                    <td colspan="{{ count($result['columns']) + 1 }}"><div class="bo-empty">{{ ($result['search']['value'] ?? null) ? translate('No records match your search') : translate('No tax collected in this period') }}</div></td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="bo-table-footer">
                    @isset($result['paginator'])
                        <span>{{ translate('Showing :from-:to of :total records', ['from' => $result['paginator']->firstItem() ?? 0, 'to' => $result['paginator']->lastItem() ?? 0, 'total' => $result['paginator']->total()]) }}</span>
                        {{ $result['paginator']->links() }}
                    @else
                        <span>{{ (isSingularCount(count($result['rows'])) ? translate('Showing :total record', ['total' => count($result['rows'])]) : translate('Showing :total records', ['total' => count($result['rows'])])) }}</span>
                    @endisset
                </div>
            </div>
        @endif
    </div>
@endsection

@push('script')
    <script src="{{ dynamicAsset(path: 'public/assets/new/back-end/js/admin/analytics/tax-report.js') }}"></script>
@endpush
