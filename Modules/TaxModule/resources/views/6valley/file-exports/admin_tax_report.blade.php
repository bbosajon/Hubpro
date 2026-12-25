<html>
<table>
    <thead>
        <tr>
            <th style="font-size: 18px">{{ translate('Admin tax report') }}</th>
        </tr>
        <tr>
            <th>{{ translate('Filter Criteria') . ' -' }}</th>
            <th></th>
            <th>
                @if ($data['from'])
                    {{ translate('From') . ' - ' . \Carbon\Carbon::parse($data['from'])->format('d M Y') }}
                    <br>
                @endif
                @if ($data['to'])
                    {{ translate('To') . ' - ' . \Carbon\Carbon::parse($data['to'])->format('d M Y') }}
                    <br>
                @endif
                {{ translate('Total amount') . ' - ' . setCurrencySymbol(amount: usdToDefaultCurrency(amount: $data['total_amount']), currencyCode: getCurrencyCode()) }}
                <br>
                {{ translate('Total tax amount') . ' - ' . setCurrencySymbol(amount: usdToDefaultCurrency(amount: $data['total_tax_amount']), currencyCode: getCurrencyCode()) }}
                <br>
                {{ translate('Search bar content') . ' - ' . (! empty($data['search']) ? $data['search'] : translate('N/A')) }}
            </th>
        </tr>
        <tr>
            <td>{{ translate('Serial') }}</td>
            <td>{{ translate('Income source') }}</td>
            <td>{{ translate('Total income') }}</td>
            <td>{{ translate('Total tax') }}</td>
        </tr>
    </thead>
    <tbody>
        @php($sourceLabels = ['admin_commission' => translate('Admin commission'), 'delivery_charge' => translate('Delivery charge')])
        @foreach ($data['taxData'] as $reportItem)
            <tr>
                <td>{{ $loop->iteration }}</td>
                <td>{{ $sourceLabels[$reportItem['type']] ?? $reportItem['type'] }}</td>
                <td>{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $reportItem['amount']), currencyCode: getCurrencyCode()) }}</td>
                <td>
                    {{ translate('Total') }} ({{ $reportItem['total_tax_percentage'] }}%) : {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $reportItem['total_tax_amount']), currencyCode: getCurrencyCode()) }}
                    @foreach ($reportItem['taxes'] as $taxItem)
                        <br>
                        {{ $taxItem['name'] }} ({{ $taxItem['tax_rate'] }}%) : {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $taxItem['applicable_amount']), currencyCode: getCurrencyCode()) }}
                    @endforeach
                </td>
            </tr>
        @endforeach
    </tbody>
</table>
</html>
