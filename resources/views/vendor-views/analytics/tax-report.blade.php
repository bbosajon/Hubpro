@extends('layouts.vendor.app')

@section('title', translate('Generate Tax Report'))
@section('title-suffix', translate('Vendor Panel Report'))

@push('css_or_js')
    <link rel="stylesheet" href="{{ dynamicAsset(path: 'public/assets/back-end/css/admin/analytics.css') }}">
@endpush

@section('content')
    <div class="content container-fluid analytics-page bo-tax-report bo-vendor-tax-report">
        <div class="bo-header">
            <div class="bo-header__title">
                <h1 class="bo-title">{{ $pageTitle }}</h1>
                <p class="bo-subtitle">{{ $pageSubtitle }}</p>
            </div>
            <div class="bo-header__actions">
                <a href="{{ route('vendor.analytics.tax') }}" class="btn bo-btn-outline"><i class="fi fi-rr-arrow-small-left"></i> {{ translate('Tax report') }}</a>
            </div>
        </div>
        @include('vendor-views.analytics.partials._view-guideline')

        <form method="GET" action="{{ route('vendor.analytics.tax-report') }}" class="bo-card bo-tax-form" data-tax-report-form>
            <input type="hidden" name="generate" value="1">
            <div class="bo-tax-form__columns bo-vendor-tax-report__fields">
                <div class="bo-tax-field">
                    <label class="form-label" for="tax-report-date-range">{{ translate('Date range') }} <span class="text-danger">*</span></label>
                    <select class="form-select" name="date_range_type" id="tax-report-date-range" data-tax-date-range>
                        @foreach($dateRangeTypes as $value => $label)
                            <option value="{{ $value }}" {{ $form['date_range_type'] === $value ? 'selected' : '' }}>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="bo-tax-form__dates {{ $form['date_range_type'] === \App\Services\New\TaxReportService::DATE_RANGE_CUSTOM ? '' : 'd-none' }}" data-tax-custom-dates>
                    <div class="bo-tax-field">
                        <label class="form-label" for="tax-report-from">{{ translate('Start date') }} <span class="text-danger">*</span></label>
                        <input type="date" class="form-control" name="from" id="tax-report-from" value="{{ $form['from'] }}" max="{{ now()->format('Y-m-d') }}" data-tax-date-from>
                    </div>
                    <div class="bo-tax-field">
                        <label class="form-label" for="tax-report-to">{{ translate('End date') }} <span class="text-danger">*</span></label>
                        <input type="date" class="form-control" name="to" id="tax-report-to" value="{{ $form['to'] }}" max="{{ now()->format('Y-m-d') }}" data-tax-date-to>
                        <div class="text-danger small mt-1 d-none" data-tax-date-error>{{ translate('The end date must be on or after the start date') }}</div>
                    </div>
                </div>
                @if($hasModuleChoice)
                    <div class="bo-tax-field">
                        <label class="form-label" for="tax-report-module">{{ translate('Module') }} <span class="text-danger">*</span></label>
                        <select class="form-select" name="business_module" id="tax-report-module">
                            @foreach($moduleOptions as $value => $label)
                                <option value="{{ $value }}" {{ $form['business_module'] === $value ? 'selected' : '' }}>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div class="bo-tax-field">
                    <label class="form-label" for="tax-report-group">{{ translate('Group by') }} <span class="text-danger">*</span></label>
                    <select class="form-select" name="group_by" id="tax-report-group">
                        @foreach($groupOptions as $value => $label)
                            <option value="{{ $value }}" {{ $form['group_by'] === $value ? 'selected' : '' }}>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="bo-tax-form__actions">
                <button type="submit" class="btn bo-btn-primary">{{ translate('Generate tax report') }}</button>
                <a href="{{ route('vendor.analytics.tax-report') }}" class="btn bo-btn-outline">{{ translate('Reset') }}</a>
            </div>
        </form>

        @if($result === null)
            <div class="bo-card bo-tax-empty">
                <span class="bo-tax-empty__icon"><i class="fi fi-rr-document"></i></span>
                <h3 class="bo-tax-empty__title">{{ translate('No tax report generated yet') }}</h3>
                <p class="bo-tax-empty__text">{{ translate('Configure the report above and select Generate tax report to view the results') }}</p>
            </div>
        @else
            <div class="bo-section-label">{{ translate('Report') }} · {{ $reportLabel }}</div>
            <div class="bo-kpis bo-kpis--{{ count($result['cards']) }} bo-tax-summary">
                @foreach($result['cards'] as $card)
                    <div class="bo-kpi">
                        <div class="bo-kpi__label">{{ $card['label'] }}</div>
                        <div class="bo-kpi__value bo-text-{{ $card['text_tone'] }}" title="{{ $card['full_value'] ?? '' }}">{{ $card['value'] }}</div>
                        @isset($card['bar'])
                            <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--{{ $card['tone'] }}" style="width: {{ $card['bar'] }}%"></div></div>
                        @endisset
                    </div>
                @endforeach
            </div>

            <div class="bo-panel bo-tax-result bo-vendor-tax-report__result">
                <div class="bo-panel__head">
                    <div>
                        <h3 class="bo-tax-result__title">{{ $result['title'] }}</h3>
                        <div class="bo-tax-result__caption">
                            @if($result['caption'])
                                {{ $result['caption'] }} ·
                            @endif
                            {{ $reportLabel }}
                        </div>
                    </div>
                    <div class="bo-vendor-tax-report__downloads">
                        <a href="{{ $result['pdf_url'] }}" class="btn bo-btn-outline bo-vendor-tax-report__download"><i class="fi fi-rr-download"></i> {{ translate('Download PDF') }}</a>
                        <a href="{{ $result['export_url'] }}" class="btn bo-btn-primary bo-vendor-tax-report__download"><i class="fi fi-rr-download"></i> {{ translate('Download Excel') }}</a>
                    </div>
                </div>
                @if($result['note'])
                    <div class="bo-vendor-tax-report__note">{{ $result['note'] }}</div>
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
                                        @if($row['breakdown'] !== [])
                                            <button type="button" class="bo-link-btn" data-tax-breakdown-toggle="tax-breakdown-{{ $rowIndex }}">{{ translate('Rates') }}</button>
                                        @else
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
                                    <td colspan="{{ count($result['columns']) + 1 }}"><div class="bo-empty">{{ translate('No tax collected in this period') }}</div></td>
                                </tr>
                            @endforelse
                            @if(count($result['rows']))
                                <tr class="bo-vendor-tax-report__total">
                                    @foreach($result['total']['cells'] as $index => $cell)
                                        <td class="{{ $index === 0 ? '' : 'text-end' }}">{{ $cell }}</td>
                                    @endforeach
                                    <td></td>
                                </tr>
                            @endif
                        </tbody>
                    </table>
                </div>
                <div class="bo-table-footer">
                    <span>{{ $result['generatedAt'] }}</span>
                </div>
            </div>
        @endif

        @if(count($earlierReportRows))
            <div class="bo-panel bo-tax-result bo-vendor-tax-report__result mt-3">
                <div class="bo-panel__head">
                    <div>
                        <h3 class="bo-tax-result__title">{{ translate('Earlier reports') }}</h3>
                        <div class="bo-tax-result__caption">{{ translate('Reports you generated before, ready to download again') }}</div>
                    </div>
                    <div class="bo-vendor-tax-report__downloads">
                        <a href="javascript:" class="btn bo-btn-outline text-danger delete-data" data-id="tax-report-delete-all">{{ translate('Delete all') }}</a>
                        <form action="{{ route('vendor.analytics.tax-report.destroy-all') }}" method="post" id="tax-report-delete-all" class="d-none">
                            @csrf
                            @method('delete')
                        </form>
                    </div>
                </div>
                <div class="bo-table-wrap">
                    <table class="bo-table">
                        <thead>
                            <tr>
                                <th>{{ translate('Report') }}</th>
                                <th>{{ translate('Date range') }}</th>
                                <th>{{ translate('Module') }}</th>
                                <th>{{ translate('Group by') }}</th>
                                <th>{{ translate('Generated on') }}</th>
                                <th class="text-end">{{ translate('Download') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($earlierReportRows as $index => $row)
                                <tr>
                                    <td>{{ $row['title'] }}</td>
                                    <td class="fw-semibold">{{ $row['date_range'] }}</td>
                                    <td class="fw-semibold">{{ $row['module'] }}</td>
                                    <td class="fw-semibold">{{ $row['group_by'] }}</td>
                                    <td class="fw-semibold">{{ $row['generated_on'] }}</td>
                                    <td class="text-end text-nowrap">
                                        <a href="{{ $row['pdf_url'] }}" class="bo-vendor-tax-report__file-link">{{ translate('PDF') }}</a>
                                        <span class="bo-vendor-tax-report__file-separator">•</span>
                                        <a href="{{ $row['excel_url'] }}" class="bo-vendor-tax-report__file-link">{{ translate('Excel') }}</a>
                                        <span class="bo-vendor-tax-report__file-separator">•</span>
                                        <a href="javascript:" class="bo-vendor-tax-report__file-link text-danger delete-data" data-id="tax-report-delete-{{ $index }}" title="{{ translate('Delete') }}">{{ translate('Delete') }}</a>
                                        <form action="{{ $row['delete_url'] }}" method="post" id="tax-report-delete-{{ $index }}" class="d-none">
                                            @csrf
                                            @method('delete')
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="bo-table-footer">
                    <span>{{ (isSingularCount(number_format($earlierReports->total())) ? translate(':count saved report', ['count' => number_format($earlierReports->total())]) : translate(':count saved reports', ['count' => number_format($earlierReports->total())])) }}</span>
                    {{ $earlierReports->links() }}
                </div>
            </div>
        @endif
    </div>
@endsection

@push('script')
    <script src="{{ dynamicAsset(path: 'public/assets/new/back-end/js/admin/analytics/tax-report.js') }}"></script>
@endpush
