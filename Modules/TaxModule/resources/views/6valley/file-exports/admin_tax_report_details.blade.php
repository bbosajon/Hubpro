@php($isCommission = $data['taxSource'] === 'admin_commission')
@php($totalTaxRate = $data['taxRates']->sum('tax_rate'))
<html>
<table>
    <thead>
        <tr>
            <th style="font-size: 18px">{{ ($isCommission ? translate('Admin commission') : translate('Delivery charge')) . ' - ' . translate('Tax details') }}</th>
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
                {{ ($isCommission ? translate('Total Commission') : translate('Total Delivery Charge')) . ' - ' . setCurrencySymbol(amount: usdToDefaultCurrency(amount: $data['totalAmount']), currencyCode: getCurrencyCode()) }}
                <br>
                {{ translate('Total tax amount') . ' - ' . setCurrencySymbol(amount: usdToDefaultCurrency(amount: $data['totalTaxAmount']), currencyCode: getCurrencyCode()) }}
                <br>
                {{ translate('Search bar content') . ' - ' . (! empty($data['search']) ? $data['search'] : translate('N/A')) }}
            </th>
        </tr>
        <tr>
            <td>{{ translate('Serial') }}</td>
            <td>{{ translate('Order ID') }}</td>
            <td>{{ translate('Transaction ID') }}</td>
            <td>{{ $isCommission ? translate('Commission') : translate('Delivery charge') }}</td>
            <td>{{ translate('Tax amount') }}</td>
        </tr>
    </thead>
    <tbody>
        @foreach ($data['transactions'] as $transaction)
            @php($sourceAmount = (float) ($isCommission ? $transaction['admin_commission'] : $transaction['delivery_charge']))
            <tr>
                <td>{{ $loop->iteration }}</td>
                <td>{{ '#' . $transaction['order_id'] }}</td>
                <td>{{ Str::upper($transaction['transaction_id']) }}</td>
                <td>{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $sourceAmount), currencyCode: getCurrencyCode()) }}</td>
                <td>
                    {{ translate('Total') }} ({{ $totalTaxRate }}%) : {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $sourceAmount * $totalTaxRate / 100), currencyCode: getCurrencyCode()) }}
                    @foreach ($data['taxRates'] as $taxRate)
                        <br>
                        {{ $taxRate['name'] }} ({{ $taxRate['tax_rate'] }}%) : {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $sourceAmount * $taxRate['tax_rate'] / 100), currencyCode: getCurrencyCode()) }}
                    @endforeach
                </td>
            </tr>
        @endforeach
    </tbody>
</table>
</html>
