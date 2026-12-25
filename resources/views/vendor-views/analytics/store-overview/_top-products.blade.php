<div class="bo-panel bo-top-products mb-4">
    <div class="bo-panel__head">
        <h3 class="bo-panel__title">{{ translate('Top selling products') }}</h3>
        <div class="d-flex align-items-center gap-3">
            <div class="bo-segmented" role="group" aria-label="{{ translate('Rank by') }}">
                <button type="button" class="{{ $filters['ranking'] === 'sales' ? 'active' : '' }}" data-report-ranking="sales">{{ translate('By sales') }}</button>
                <button type="button" class="{{ $filters['ranking'] === 'quantity' ? 'active' : '' }}" data-report-ranking="quantity">{{ translate('By quantity') }}</button>
            </div>
            <a href="{{ route('vendor.analytics.products') }}" class="bo-section-link">{{ translate('Products report') }} <i class="fi fi-rr-arrow-small-right"></i></a>
        </div>
    </div>
    @if(count($topProducts))
        <div class="bo-table-wrap">
            <table class="bo-table">
                <thead>
                <tr>
                    <th>#</th>
                    <th>{{ translate('Product') }}</th>
                    <th>{{ translate('Category') }}</th>
                    <th>{{ translate('Module') }}</th>
                    <th class="text-end">{{ translate('Qty sold') }}</th>
                    <th class="text-end">{{ translate('Sales') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach($topProducts as $index => $product)
                    <tr>
                        <td class="bo-table__rank {{ $index === 0 ? 'bo-table__rank--top' : '' }}">{{ $index + 1 }}</td>
                        <td>{{ $product['name'] }}</td>
                        <td>{{ $product['category'] }}</td>
                        <td>{{ $product['module'] }}</td>
                        <td class="text-end">{{ $product['quantity'] }}</td>
                        <td class="text-end font-weight-bold" title="{{ $product['full_sales'] }}">{{ $product['sales'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @else
        <div class="bo-empty">{{ translate('No sales in this period') }}</div>
    @endif
</div>
