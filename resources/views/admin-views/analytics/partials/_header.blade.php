<form method="GET" action="{{ $filterUrl }}" class="bo-header analytics-filter-form">
    <div class="bo-header__title">
        <h1 class="bo-title">{{ $pageTitle }}</h1>
        <p class="bo-subtitle">{{ $pageSubtitle }}</p>
    </div>
    <div class="bo-header__actions">
        @if($showPeriodFilter ?? true)
            <select name="period" class="form-select bo-select" data-report-period aria-label="{{ translate('Date range') }}">
                @foreach($filters['periods'] as $value => $label)
                    <option value="{{ $value }}" {{ $filters['period'] === $value ? 'selected' : '' }}>{{ $label }}</option>
                @endforeach
            </select>
            <div class="bo-custom-range {{ $filters['period'] === \App\Enums\AnalyticsPeriod::CUSTOM ? '' : 'd-none' }}" data-report-custom-range>
                <input type="date" name="from" class="form-control bo-select" value="{{ $filters['from'] }}" data-report-date aria-label="{{ translate('Start date') }}">
                <input type="date" name="to" class="form-control bo-select" value="{{ $filters['to'] }}" data-report-date aria-label="{{ translate('End date') }}">
            </div>
        @endif
        @isset($scopeFilter)
            <select name="scope" class="form-select bo-select" data-report-submit aria-label="{{ translate('Ownership') }}">
                @foreach($scopeFilter['options'] as $value => $label)
                    <option value="{{ $value }}" {{ $scopeFilter['value'] === $value ? 'selected' : '' }}>{{ $label }}</option>
                @endforeach
            </select>
        @endisset
        @if(($showModuleFilter ?? true) && $filters['has_module_choice'])
            <select name="business_module" class="form-select bo-select text-capitalize" data-report-submit aria-label="{{ translate('Business module') }}">
                @foreach($filters['modules'] as $value => $label)
                    <option value="{{ $value }}" {{ $filters['business_module'] === $value ? 'selected' : '' }}>{{ $label }}</option>
                @endforeach
            </select>
        @endif
        <input type="hidden" name="interval" value="{{ $filters['interval'] }}" data-report-interval-input>
        <input type="hidden" name="ranking" value="{{ $filters['ranking'] }}" data-report-ranking-input>
        @isset($actionLink)
            <a href="{{ $actionLink['url'] }}" class="btn bo-btn-outline">
                <i class="fi fi-rr-document"></i> {{ $actionLink['label'] }}
            </a>
        @endisset
        @if(isset($overviewExportUrl) || isset($exportUrl))
            <a href="{{ $overviewExportUrl ?? $exportUrl }}" class="btn bo-btn-outline">
                <i class="fi fi-rr-download"></i> {{ translate('Export') }}
            </a>
        @endif
    </div>
</form>
<div class="bo-period-note">
    {{ $periodLabel }}
</div>
