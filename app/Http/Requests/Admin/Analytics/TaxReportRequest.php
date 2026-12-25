<?php

namespace App\Http\Requests\Admin\Analytics;

use App\Enums\BusinessModule;
use App\Http\Requests\BaseRequest;
use App\Services\New\TaxReportService;
use App\Traits\ReportPageRedirectTrait;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Modules\TaxModule\app\Services\New\TaxService;

class TaxReportRequest extends BaseRequest
{
    use ReportPageRedirectTrait;

    public const TYPE_ADMIN = 'admin';

    public const TYPE_VENDOR = 'vendor';

    public const TYPE_CUSTOMER = 'customer';

    public const TYPES = [self::TYPE_ADMIN, self::TYPE_VENDOR, self::TYPE_CUSTOMER];

    public const SHOP_ALL = 'all';

    public const DATE_FORMAT = 'm/d/Y';

    private const DATE_SEPARATOR = ' - ';

    public function rules(): array
    {
        return [
            'type' => ['nullable', Rule::in(self::TYPES)],
            'generate' => ['nullable', 'boolean'],
            'date_range_type' => ['nullable', Rule::in(TaxReportService::DATE_RANGE_TYPES)],
            'from' => ['nullable', 'required_if:date_range_type,'.TaxReportService::DATE_RANGE_CUSTOM, 'date'],
            'to' => ['nullable', 'required_if:date_range_type,'.TaxReportService::DATE_RANGE_CUSTOM, 'date', 'after_or_equal:from'],
            'calculate_tax_on' => ['nullable', Rule::in(TaxReportService::CALCULATE_ON_OPTIONS)],
            'tax_rate' => ['nullable', 'array'],
            'tax_rate.*' => ['integer'],
            'tax_on_order_commission' => ['nullable', 'array'],
            'tax_on_order_commission.*' => ['integer'],
            'tax_on_delivery_charge_commission' => ['nullable', 'array'],
            'tax_on_delivery_charge_commission.*' => ['integer'],
            'tax_on_entry_fee' => ['nullable', 'array'],
            'tax_on_entry_fee.*' => ['integer', Rule::in($this->auctionTaxIds())],
            'shop_id' => ['nullable', 'regex:/^('.self::SHOP_ALL.'|\d+)$/'],
            'customer_id' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'type.in' => translate('Choose admin, vendor or customer tax'),
            'generate.boolean' => translate('Choose a valid action'),
            'date_range_type.in' => translate('Choose a valid date range'),
            'from.required_if' => translate('Select a start date for the custom date range'),
            'from.date' => translate('Enter a valid start date'),
            'to.required_if' => translate('Select an end date for the custom date range'),
            'to.date' => translate('Enter a valid end date'),
            'to.after_or_equal' => translate('The end date must be on or after the start date'),
            'calculate_tax_on.in' => translate('Choose how the tax should be calculated'),
            'tax_rate.array' => translate('Choose a valid tax rate'),
            'tax_rate.*.integer' => translate('Choose a valid tax rate'),
            'tax_on_order_commission.array' => translate('Choose a valid tax rate for order commission'),
            'tax_on_order_commission.*.integer' => translate('Choose a valid tax rate for order commission'),
            'tax_on_delivery_charge_commission.array' => translate('Choose a valid tax rate for delivery charge'),
            'tax_on_delivery_charge_commission.*.integer' => translate('Choose a valid tax rate for delivery charge'),
            'tax_on_entry_fee.array' => translate('Choose a valid tax rate for entry fee'),
            'tax_on_entry_fee.*.integer' => translate('Choose a valid tax rate for entry fee'),
            'tax_on_entry_fee.*.in' => translate('Choose a valid tax rate for entry fee'),
            'shop_id.regex' => translate('Choose a valid vendor or store'),
            'customer_id.integer' => translate('Choose a valid customer'),
            'page.integer' => translate('Choose a valid page'),
            'page.min' => translate('Choose a valid page'),
            'search.string' => translate('Enter valid search text'),
            'search.max' => translate('Search text may not be longer than 255 characters'),
        ];
    }

    public function reportType(): string
    {
        return $this->validated('type') ?? self::TYPE_ADMIN;
    }

    public function dateRangeType(): string
    {
        return $this->validated('date_range_type') ?? TaxReportService::DATE_RANGE_THIS_FISCAL_YEAR;
    }

    public function calculateTaxOn(): string
    {
        return $this->validated('calculate_tax_on') ?? TaxReportService::CALCULATE_ON_ALL_SOURCE;
    }

    public function isGenerating(): bool
    {
        return (bool) $this->validated('generate');
    }

    public function dateRange(): array
    {
        if ($this->dateRangeType() === TaxReportService::DATE_RANGE_CUSTOM && $this->validated('from') && $this->validated('to')) {
            return [Carbon::parse($this->validated('from'))->startOfDay(), Carbon::parse($this->validated('to'))->endOfDay()];
        }

        return [Carbon::now()->startOfYear(), Carbon::now()->endOfYear()];
    }

    public function datesParameter(): string
    {
        [$from, $to] = $this->dateRange();

        return $from->format(self::DATE_FORMAT).self::DATE_SEPARATOR.$to->format(self::DATE_FORMAT);
    }

    public function taxRateIds(): array
    {
        return $this->validated('tax_rate') ?? [];
    }

    public function orderCommissionTaxIds(): array
    {
        return $this->validated('tax_on_order_commission') ?? [];
    }

    public function deliveryChargeTaxIds(): array
    {
        return $this->validated('tax_on_delivery_charge_commission') ?? [];
    }

    public function entryFeeTaxIds(): array
    {
        return $this->validated('tax_on_entry_fee') ?? [];
    }

    public function selectedTaxIds(): array
    {
        return array_values(array_unique(array_filter([...$this->taxRateIds(), ...$this->orderCommissionTaxIds(), ...$this->deliveryChargeTaxIds(), ...$this->entryFeeTaxIds()])));
    }

    public function shopId(): ?int
    {
        $shopId = $this->validated('shop_id');

        return $shopId === null || $shopId === self::SHOP_ALL ? null : (int) $shopId;
    }

    public function searchValue(): ?string
    {
        $search = trim((string) $this->validated('search'));

        return $search === '' ? null : $search;
    }

    public function customerId(): ?int
    {
        return $this->validated('customer_id') ? (int) $this->validated('customer_id') : null;
    }

    private function auctionTaxIds(): array
    {
        return app(TaxService::class)->getList(dataLimit: 'all', filters: ['business_module' => BusinessModule::AUCTION])->pluck('id')->all();
    }
}
