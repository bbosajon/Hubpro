@php($taxOnLabels = ['basic' => translate('Order tax'), 'tax_on_delivery_charge' => translate('Tax on delivery charge')])
@php($taxTypeLabels = ['order_wise' => translate('Order wise'), 'product_wise' => translate('Product wise'), 'category_wise' => translate('Category wise')])
<html>
<table>
    <thead>
        <tr>
            <th style="font-size: 18px">{{ translate('Vendor VAT report') }}</th>
        </tr>
        <tr>
            <th>{{ translate('Filter Criteria') . ' -' }}</th>
            <th></th>
            <th>
                @if (isset($data['shop']))
                    {{ translate('Store name') . ' - ' . $data['shop']->name }}
                    <br>
                @endif
                @if (isset($data['startDate']))
                    {{ translate('From') . ' - ' . $data['startDate']->format('d M Y') }}
                    <br>
                @endif
                @if (isset($data['endDate']))
                    {{ translate('To') . ' - ' . $data['endDate']->format('d M Y') }}
                    <br>
                @endif
                {{ translate('Total orders') . ' - ' . ($data['totalOrders'] ?? 0) }}
                <br>
                {{ translate('Total order amount') . ' - ' . setCurrencySymbol(amount: usdToDefaultCurrency(amount: $data['totalOrderAmount'] ?? 0), currencyCode: getCurrencyCode()) }}
                <br>
                {{ translate('Total tax') . ' - ' . setCurrencySymbol(amount: usdToDefaultCurrency(amount: $data['totalTax'] ?? 0), currencyCode: getCurrencyCode()) }}
                <br>
                {{ translate('Search bar content') . ' - ' . (! empty($data['search']) ? $data['search'] : translate('N/A')) }}
            </th>
        </tr>
        <tr>
            <td>{{ translate('Serial') }}</td>
            <td>{{ translate('Order ID') }}</td>
            <td>{{ translate('Order date') }}</td>
            <td>{{ translate('Order amount') }}</td>
            <td>{{ translate('VAT Type') }}</td>
            <td>{{ translate('VAT Amount') }}</td>
        </tr>
    </thead>
    <tbody>
        @foreach ($data['orderTransactions'] as $orderTransaction)
            @php($orderTaxes = $orderTransaction->orderTaxes ?? collect())
            <tr>
                <td>{{ $loop->iteration }}</td>
                <td>{{ '#' . $orderTransaction['order_id'] }}</td>
                <td>{{ $orderTransaction->order?->created_at?->format('d M Y') ?? translate('N/A') }}</td>
                <td>{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $orderTransaction['order_amount']), currencyCode: getCurrencyCode()) }}</td>
                <td>{{ $orderTransaction->order?->tax_model === 'include' ? translate('Tax Included') : ($taxTypeLabels[$orderTaxes->first()?->tax_type ?? 'order_wise'] ?? translate('Order wise')) }}</td>
                <td>
                    {{ translate('Total') . ' : ' . setCurrencySymbol(amount: usdToDefaultCurrency(amount: $orderTaxes->isNotEmpty() ? $orderTaxes->sum('tax_amount') : ($orderTransaction->order?->total_tax_amount ?? 0)), currencyCode: getCurrencyCode()) }}
                    @foreach ($orderTaxes->groupBy('tax_on')->sortKeys() as $taxOn => $taxOnGroup)
                        @foreach ($taxOnGroup->groupBy('tax_name') as $taxName => $taxNameGroup)
                            <br>
                            {{ ($taxOnLabels[$taxOn] ?? translate('Order tax')) . ' · ' . $taxName . ' : ' . setCurrencySymbol(amount: usdToDefaultCurrency(amount: $taxNameGroup->sum('tax_amount')), currencyCode: getCurrencyCode()) }}
                        @endforeach
                    @endforeach
                </td>
            </tr>
        @endforeach
    </tbody>
</table>
</html>
