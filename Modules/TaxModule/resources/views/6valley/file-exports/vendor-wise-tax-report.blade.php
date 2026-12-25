@php($taxOnLabels = ['basic' => translate('Order tax'), 'tax_on_delivery_charge' => translate('Tax on delivery charge')])
<html>
<table>
    <thead>
        <tr>
            <th style="font-size: 18px">{{ translate('Vendor tax report') }}</th>
        </tr>
        <tr>
            <th>{{ translate('Filter Criteria') . ' -' }}</th>
            <th></th>
            <th>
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
            <td>{{ translate('Vendor or store') }}</td>
            <td>{{ translate('Total orders') }}</td>
            <td>{{ translate('Total order amount') }}</td>
            <td>{{ translate('VAT Amount') }}</td>
        </tr>
    </thead>
    <tbody>
        @forelse ($data['shopTaxList'] as $shopTaxItem)
            @php($shopItem = $shopTaxItem->first()->shop ?? null)
            <tr>
                <td>{{ $loop->iteration }}</td>
                <td>
                    {{ $shopItem['name'] ?? translate('N/A') }}
                    @if (! empty($shopItem['contact']))
                        <br>
                        {{ $shopItem['contact'] }}
                    @endif
                </td>
                <td>{{ count($shopTaxItem) }}</td>
                <td>{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $shopTaxItem->sum('order_amount')), currencyCode: getCurrencyCode()) }}</td>
                <td>
                    {{ translate('Total') . ' : ' . setCurrencySymbol(amount: usdToDefaultCurrency(amount: $shopTaxItem->sum('tax')), currencyCode: getCurrencyCode()) }}
                    @foreach ($shopTaxItem->pluck('orderTaxes')->flatten()->groupBy('tax_on')->sortKeys() as $taxOn => $taxOnGroup)
                        @foreach ($taxOnGroup->groupBy('tax_name') as $taxName => $taxNameGroup)
                            <br>
                            {{ ($taxOnLabels[$taxOn] ?? translate('Order tax')) . ' · ' . $taxName . ' : ' . setCurrencySymbol(amount: usdToDefaultCurrency(amount: $taxNameGroup->sum('tax_amount')), currencyCode: getCurrencyCode()) }}
                        @endforeach
                    @endforeach
                </td>
            </tr>
        @empty
            <tr><td colspan="5">{{ translate('No data found') }}</td></tr>
        @endforelse
    </tbody>
</table>
</html>
