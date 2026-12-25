<div class="bo-section-label mb-1">{{ translate('Product performance') }}</div>
<div class="bo-section-caption">{{ translate('Top products, category breakdown and brand ranking') }}</div>
<div class="bo-panel bo-top-products mb-4">
    <div class="bo-panel__head">
        <h3 class="bo-panel__title">{{ translate('Top selling products') }}</h3>
        <div class="d-flex align-items-center gap-3">
            <div class="bo-segmented" role="group" aria-label="{{ translate('Rank by') }}">
                <button type="button" class="{{ $filters['ranking'] === 'sales' ? 'active' : '' }}" data-report-ranking="sales">{{ translate('By sales') }}</button>
                <button type="button" class="{{ $filters['ranking'] === 'quantity' ? 'active' : '' }}" data-report-ranking="quantity">{{ translate('By quantity') }}</button>
            </div>
            <a href="{{ route('admin.retail.products.list', ['type' => 'in-house']) }}" class="bo-section-link">{{ translate('View all products') }} <i class="fi fi-rr-arrow-small-right"></i></a>
        </div>
    </div>
    @if(count($topProducts))
        <div class="bo-table-wrap">
            <table class="bo-table">
                <thead>
                <tr>
                    <th>#</th>
                    <th>{{ translate('Product') }}</th>
                    <th>{{ translate('Vendor') }}</th>
                    <th class="text-end">{{ translate('Qty sold') }}</th>
                    <th class="text-end">{{ translate('Sales') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach($topProducts as $index => $product)
                    <tr>
                        <td class="bo-table__rank {{ $index === 0 ? 'bo-table__rank--top' : '' }}">{{ $index + 1 }}</td>
                        <td>{{ $product['name'] }}</td>
                        <td>{{ $product['store'] }}</td>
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
<div class="row bo-row-gap">
    @foreach([['title' => translate('Category performance'), 'rows' => $categories, 'tone' => 'category'], ['title' => translate('Brand performance'), 'rows' => $brands, 'tone' => 'brand']] as $block)
        <div class="col-lg-6">
            <div class="bo-panel">
                <div class="bo-panel__head"><h3 class="bo-panel__title">{{ $block['title'] }}</h3></div>
                @if(count($block['rows']))
                    <div class="bo-bars">
                        @foreach($block['rows'] as $row)
                            <div>
                                <div class="bo-bar__row">
                                    <span class="bo-bar__name">{{ $row['name'] }}</span>
                                    <span class="bo-bar__meta">{{ $row['share'] }}%</span>
                                    <span class="bo-bar__meta">{{ (isSingularCount($row['orders']) ? translate(':count order', ['count' => $row['orders']]) : translate(':count orders', ['count' => $row['orders']])) }}</span>
                                    <span class="bo-bar__amount" title="{{ $row['full_value'] }}">{{ $row['value'] }}</span>
                                </div>
                                <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--{{ $block['tone'] }}" style="width: {{ $row['bar'] }}%"></div></div>
                            </div>
                        @endforeach
                    </div>
                @else
                    <div class="bo-empty">{{ translate('No sales in this period') }}</div>
                @endif
            </div>
        </div>
    @endforeach
</div>
