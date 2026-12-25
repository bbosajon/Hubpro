<div class="bo-tax-field">
    <label class="form-label" for="tax-report-date-range">{{ translate('Date range type') }} <span class="text-danger">*</span></label>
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
