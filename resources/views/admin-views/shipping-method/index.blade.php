@extends('layouts.admin.app')

@section('title', translate('Shipping Method'))

@push('css_or_js')
    <link rel="stylesheet" href="{{ dynamicAsset(path: 'public/assets/back-end/css/admin/shipping-method.css') }}">
@endpush

@section('content')
    <div class="content container-fluid">
        <div class="mb-3 mb-sm-20 d-flex flex-wrap align-items-center justify-content-between gap-3">
            <h2 class="h1 mb-0 text-capitalize d-flex flex-column flex-sm-row align-items-sm-center gap-sm-2">
                {{ translate('Business Setup') }}
            </h2>

            @include('admin-views.business-settings._business-module-switcher')
        </div>

        @include('admin-views.business-settings.business-setup-inline-menu')

        <form action="{{ route($routeNames['responsibility']) }}"
              method="post">
            @csrf
            @php($shippingMethod = $responsibilityValue)
            <div class="card mb-3">
                <div class="card-body">
                    <div class="mb-3 mb-sm-20">
                        <h3 class="text-capitalize">{{ translate('Shipping Responsibility') }}</h3>
                        <p class="mb-0 fs-12">
                            {{ translate('Set up the shipping responsibility and associated charges for order delivery.') }}
                        </p>
                    </div>
                    <div class="p-12 p-sm-20 bg-section rounded">
                        <div class="form-group mb-20">
                            <div class="bg-white p-3 rounded">
                                <div class="row g-4">
                                    <div class="col-xl-6 col-md-6">
                                        <div class="form-check d-flex gap-3">
                                            <input type="hidden" name="id" value="{{ isset($shippingMethod->id) ? $shippingMethod->id : null }}">
                                            <input
                                                class="form-check-input radio--input radio--input_lg custom-modal-plugin"
                                                type="radio" value="inhouse_shipping" name="shipping_method"
                                                id="inhouse-shipping"
                                                {{ $shippingMethod == 'inhouse_shipping' ? 'checked' : '' }}
                                                data-modal-type="input-change"
                                                data-on-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/inhouse-shipping.png') }}"
                                                data-off-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/inhouse-shipping.png') }}"
                                                data-on-title="{{ translate('Change the shipping responsibility to Inhouse') . '?' }}"
                                                data-off-title="{{ translate('Change the shipping responsibility to Inhouse') . '?' }}"
                                                data-on-message="<p>{{ translate('Admin will handle the shipping responsibilities when you choose inhouse shipping method') . '.' }}</p>"
                                                data-off-message="<p>{{ translate('Admin will handle the shipping responsibilities when you choose inhouse shipping method') . '.' }}</p>">
                                            <div class="flex-grow-1">
                                                <label for="inhouse-shipping"
                                                       class="form-label text-dark fw-semibold mb-1 text-capitalize">
                                                    {{ translate('Inhouse shipping') }}
                                                </label>
                                                <p class="fs-12 mb-3">
                                                    {{ translate('Admin will handle the shipping responsibilities when you choose inhouse shipping method') }}
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-xl-6 col-md-6">
                                        <div class="form-check d-flex gap-3">
                                            <input
                                                class="form-check-input radio--input radio--input_lg custom-modal-plugin"
                                                type="radio" value="sellerwise_shipping" name="shipping_method"
                                                id="seller-wise-shipping"
                                                {{ $shippingMethod == 'sellerwise_shipping' ? 'checked' : '' }}
                                                data-modal-type="input-change"
                                                data-on-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/vendor-wise-shipping.png') }}"
                                                data-off-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/vendor-wise-shipping.png') }}"
                                                data-on-title="{{ translate('Change the shipping responsibility to Vendor Wise') . '?' }}"
                                                data-off-title="{{ translate('Change the shipping responsibility to Vendor Wise') . '?' }}"
                                                data-on-message="<p>{{ translate('The vendor handles shipping for vendor-wise orders.') . '.' }}</p>"
                                                data-off-message="<p>{{ translate('The vendor handles shipping for vendor-wise orders.') . '.' }}</p>">
                                            <div class="flex-grow-1">
                                                <label for="seller-wise-shipping"
                                                       class="form-label text-dark fw-semibold mb-1 text-capitalize">
                                                    {{ translate('Vendor wise shipping') }}
                                                </label>
                                                <p class="fs-12 mb-3">
                                                    {{ translate('Vendors handle shipping when you choose vendor wise shipping.') }}
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="d-flex justify-content-end flex-wrap gap-3">
                            <button type="reset" class="btn btn-secondary px-4 w-120">
                                {{ translate('Reset') }}
                            </button>
                            <button type="submit" class="btn btn-primary px-4 w-120">
                                <i class="fi fi-sr-disk"></i>
                                {{ translate('Submit') }}
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </form>

        @if ($isCourierAddonPublished)
            <div class="card mb-3">
                <div class="card-body">
                    <form action="{{ route($routeNames['third_party_mode']) }}"
                          method="post" id="third-party-delivery-mode-form">
                        @csrf
                        <div class="d-flex justify-content-between align-items-center gap-4 flex-wrap">
                            <div class="flex-1">
                                <h3 class="text-capitalize">{{ translate('Third Party Delivery Service') }}</h3>
                                <p class="mb-0 fs-12">
                                    {{ translate('Ship orders through your integrated third-party delivery partners.') }}
                                    {{ translate('Your shipping methods stay available; when off, every order uses the default.') }}
                                </p>
                            </div>
                            <div class="p-3 bg-section rounded d-flex align-items-center gap-3 flex-shrink-0 ms-auto">
                                <label class="form-label fw-semibold mb-0 text-capitalize" for="third-party-delivery-mode">
                                    {{ translate('Third Party Delivery Mode') }}
                                </label>
                                <label class="switcher" for="third-party-delivery-mode">
                                    <input class="switcher_input custom-modal-plugin" type="checkbox" value="1"
                                           name="status" id="third-party-delivery-mode"
                                           {{ $isThirdPartyDeliveryEnabled ? 'checked' : '' }}
                                           data-modal-type="input-change-form"
                                           data-modal-form="#third-party-delivery-mode-form"
                                           data-on-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/third-party-delivery.png') }}"
                                           data-off-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/third-party-delivery.png') }}"
                                           data-on-title="{{ translate('Want to Turn ON :item', ['item' => translate('Third Party Delivery Mode')]) . '?' }}"
                                           data-off-title="{{ translate('Want to Turn OFF :item', ['item' => translate('Third Party Delivery Mode')]) . '?' }}"
                                           data-on-message="<p>{{ translate('Makes delivery partners selectable on the order details page.') . '.' }}</p>"
                                           data-off-message="<p>{{ translate('Turning this off hides delivery partners on the order details page.') . '.' }}</p>"
                                           data-on-button-text="{{ translate('Turn On') }}"
                                           data-off-button-text="{{ translate('Turn Off') }}">
                                    <span class="switcher_control"></span>
                                </label>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            @if ($isThirdPartyDeliveryEnabled)
                <div class="card mb-3">
                    <div class="card-body">
                        <form action="{{ route($routeNames['vendor_partner_setup']) }}"
                              method="post" id="vendor-delivery-partner-setup-form">
                            @csrf
                            <div class="d-flex justify-content-between align-items-center gap-4 flex-wrap">
                                <div class="flex-1">
                                    <h3 class="text-capitalize">{{ translate('Vendor Delivery Partner Setup') }}</h3>
                                    <p class="mb-0 fs-12">
                                        {{ translate('Vendors connect their own delivery partner accounts and credentials.') }}
                                    </p>
                                </div>
                                <div class="p-3 bg-section rounded d-flex align-items-center gap-3 flex-shrink-0 ms-auto">
                                    <label class="form-label fw-semibold mb-0 text-capitalize" for="vendor-delivery-partner-setup">
                                        {{ translate('Vendor Delivery Partner Setup') }}
                                    </label>
                                    <label class="switcher" for="vendor-delivery-partner-setup">
                                        <input class="switcher_input custom-modal-plugin" type="checkbox" value="1"
                                               name="status" id="vendor-delivery-partner-setup"
                                               {{ $isVendorDeliveryPartnerSetupEnabled ? 'checked' : '' }}
                                               data-modal-type="input-change-form"
                                               data-modal-form="#vendor-delivery-partner-setup-form"
                                               data-on-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/third-party-delivery.png') }}"
                                               data-off-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/third-party-delivery.png') }}"
                                               data-on-title="{{ translate('Want to let vendors set up their own delivery partners') . '?' }}"
                                               data-off-title="{{ translate('Want to stop vendors setting up their own delivery partners') . '?' }}"
                                               data-on-message="<p>{{ translate('Each vendor gets an integration page and their own carrier accounts.') . '.' }}</p>"
                                               data-off-message="<p>{{ translate('Hidden from vendors. Their saved credentials are kept but unused.') . '.' }}</p>"
                                               data-on-button-text="{{ translate('Turn On') }}"
                                               data-off-button-text="{{ translate('Turn Off') }}">
                                        <span class="switcher_control"></span>
                                    </label>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            @endif
        @endif

        <div class="card mb-3">
            <div class="card-body">
                <div class="mb-4">
                    <h3 class="text-capitalize">{{ translate('Shipping Methods') }}</h3>
                    <p class="mb-0 fs-12">
                        {{ translate('Setup how you want to calculate shipping charge for order delivery') }}
                    </p>
                </div>
                <div class="p-12 p-sm-20 bg-section rounded">
                    <form action="{{ route($routeNames['type']) }}" method="post" id="shipping-type-form">
                        @csrf
                        <div class="form-group">
                            <div class="bg-white p-3 rounded">
                                @php($shippingType = isset($adminShipping) ? $adminShipping['shipping_type'] : 'order_wise')
                                <div class="row g-4">
                                    <div class="col-xl-4 col-md-6">
                                        <div class="form-check d-flex gap-3">
                                            <input
                                                class="form-check-input radio--input radio--input_lg custom-modal-plugin"
                                                type="radio" value="order_wise" name="shippingType"
                                                id="order_wise" {{ $shippingType == 'order_wise' ? 'checked' : '' }}

                                                data-modal-type="input-change-form"
                                                data-modal-form="#shipping-type-form"
                                                data-on-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/category-wise-shipping.png') }}"
                                                data-off-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/category-wise-shipping.png') }}"
                                                data-on-title="{{ translate('Want to Turn ON :item', ['item' => translate('Order wise shipping method')]) . '?' }}"
                                                data-off-title="{{ translate('Want to Turn ON :item', ['item' => translate('Order wise shipping method')]) . '?' }}"
                                                data-on-message="<p>{{ translate('Makes this shipping option selectable at checkout.') . '.' }}</p>"
                                                data-off-message="<p>{{ translate('Turning this off hides the shipping option at checkout.') . '.' }}</p>">
                                            <div class="flex-grow-1">
                                                <label for="order_wise" class="form-label text-dark fw-semibold mb-1 text-capitalize">
                                                    {{ translate('Order wise') }}
                                                </label>
                                                <p class="fs-12 mb-3">
                                                    {{ translate('Set the shipping cost by order amount and delivery time.') }}
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-xl-4 col-md-6">
                                        <div class="form-check d-flex gap-3">
                                            <input
                                                class="form-check-input radio--input radio--input_lg custom-modal-plugin"
                                                type="radio" value="category_wise" name="shippingType"
                                                id="category_wise" {{ $shippingType == 'category_wise' ? 'checked' : '' }}

                                                data-modal-type="input-change-form"
                                                data-modal-form="#shipping-type-form"
                                                data-on-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/category-wise-shipping.png') }}"
                                                data-off-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/category-wise-shipping.png') }}"
                                                data-on-title="{{ translate('Change Shipping Method to Category Wise') . '?' }}"
                                                data-off-title="{{ translate('Change Shipping Method to Category Wise') . '?' }}"
                                                data-on-message="<p>{{ translate('Category-wise shipping needs a shipping cost set on every category.') . '.' }}</p>"
                                                data-off-message="<p>{{ translate('Category-wise shipping needs a shipping cost set on every category.') . '.' }}</p>">
                                            <div class="flex-grow-1">
                                                <label for="category_wise" class="form-label text-dark fw-semibold mb-1 text-capitalize">
                                                    {{ translate('Category wise') }}
                                                </label>
                                                <p class="fs-12 mb-3">
                                                    {{ translate('Set a shipping cost per category so the right amount charges.') }}
                                                </p>
                                            </div>
                                        </div>

                                    </div>
                                    <div class="col-xl-4 col-md-6">
                                        <div class="form-check d-flex gap-3">
                                            <input
                                                class="form-check-input radio--input radio--input_lg custom-modal-plugin"
                                                type="radio" value="product_wise" name="shippingType"
                                                id="product_wise" {{ $shippingType == 'product_wise' ? 'checked' : '' }}

                                                data-modal-type="input-change-form"
                                                data-modal-form="#shipping-type-form"
                                                data-on-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/category-wise-shipping.png') }}"
                                                data-off-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/category-wise-shipping.png') }}"
                                                data-on-title="{{ translate('Change Shipping Method to Product Wise') . '?' }}"
                                                data-off-title="{{ translate('Change Shipping Method to Product Wise') . '?' }}"
                                                data-on-message="<p>{{ translate('Product-wise shipping needs a shipping cost set on every product.') . '.' }}</p>"
                                                data-off-message="<p>{{ translate('Product-wise shipping needs a shipping cost set on every product.') . '.' }}</p>">
                                            <div class="flex-grow-1">
                                                <label for="product_wise" class="form-label text-dark fw-semibold mb-1 text-capitalize">
                                                    {{ translate('Product wise') }}
                                                </label>
                                                <p class="fs-12 mb-3">
                                                    {{ translate('Set a shipping cost for each product to enable individual fees.') }}
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-body d-flex flex-column gap-20">
                <div id="order_wise_shipping" @style(['display: none' => $shippingType !== 'order_wise'])>
                    <div class="d-flex flex-column gap-20">
                        <div class="card card-sm shadow-2">
                            <div class="card-body">
                                <div class="mb-4">
                                    <h3 class="text-capitalize">
                                        {{ translate('Add order wise shipping method') }}
                                    </h3>
                                    <p class="mb-0 fs-12">
                                        {{ translate('Set up shipping fee calculation based on order and shipping time.') }}
                                    </p>
                                </div>
                                <form action="{{route($routeNames['store'])}}" method="post" class="form-advance-validation  form-advance-inputs-validation form-advance-file-validation non-ajax-form-validate" novalidate="novalidate">
                                    @csrf
                                    <div class="px-20 py-4 bg-section rounded mb-20">
                                        <div class="row g-4">
                                            <div class="col-xl-4 col-md-6">
                                                <div class="form-group mb-0">
                                                    <label class="form-label text-capitalize" for="">
                                                        {{ translate('Title') }}
                                                        <span class="text-danger">*</span>
                                                        <span class="tooltip-icon" data-bs-toggle="tooltip"
                                                              data-bs-placement="right" data-bs-title="{{ translate('Enter the title that will be shown for this shipping method') }}">
                                                            <i class="fi fi-sr-info"></i>
                                                        </span>
                                                    </label>
                                                    <input type="text" name="title" class="form-control" maxlength="100"
                                                           placeholder="{{ translate('Enter the title that will be shown for this shipping method') }}"    data-required-msg="{{ translate(':field is required', ['field' => translate('Title')]) }}" required>
                                                </div>
                                            </div>
                                            <div class="col-xl-4 col-md-6">
                                                <div class="form-group mb-0">
                                                    <label class="form-label text-capitalize"
                                                           for="">{{ translate('Shipping Duration') }}
                                                        <span class="text-danger">*</span>
                                                        <span class="tooltip-icon" data-bs-toggle="tooltip"
                                                              data-bs-placement="right"
                                                              data-bs-title="{{ translate('Set up the timeframe for the shipping method') }}">
                                                            <i class="fi fi-sr-info"></i>
                                                        </span>
                                                    </label>
                                                    <input type="text" class="form-control" name="duration" id="duration"
                                                           maxlength="20" placeholder="{{ translate('Ex').': 4-6 Days' }}" data-required-msg="{{ translate(':field is required', ['field' => translate('Shipping Duration')]) }}" required>
                                                </div>
                                            </div>
                                            <div class="col-xl-4 col-md-6">
                                                <div class="form-group mb-0">
                                                    <label class="form-label text-capitalize" for="">
                                                        {{ translate('Shipping Cost') }}
                                                        <span class="text-danger">*</span>
                                                        <span class="tooltip-icon" data-bs-toggle="tooltip"
                                                              data-bs-placement="right"
                                                              data-bs-title="{{ translate('Define the cost based on the time frame') }}">
                                                            <i class="fi fi-sr-info"></i>
                                                        </span>
                                                    </label>
                                                    <input type="number" min="0" step="0.01" max="1000000"
                                                           name="cost" class="form-control"
                                                           placeholder="{{ translate('Define the cost based on the time frame') }}:"   data-required-msg="{{ translate(':field is required', ['field' => translate('Shipping Cost')]) }}" required="">
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="d-flex justify-content-end flex-wrap gap-3">
                                        <button type="reset" class="btn btn-secondary px-4 w-120">
                                            {{ translate('Reset') }}
                                        </button>
                                        <button type="submit" class="btn btn-primary px-4 w-120">
                                            <i class="fi fi-sr-disk"></i>
                                            {{ translate('Submit') }}
                                        </button>
                                    </div>
                                </form>
                            </div>
                        </div>
                        <div class="card shadow-2">
                            <div class="card-body">
                                <div class="d-flex flex-column gap-20">
                                    <div class="d-flex justify-content-between align-items-center gap-20 flex-wrap">
                                        <h4 class="text-capitalize">{{ translate('List of order wise shipping method') }}
                                            <span class="badge text-dark bg-body-secondary fw-semibold rounded-50">{{ $shippingMethods->count() }}</span>
                                        </h4>
                                        <form action="{{route($routeNames['self'])}}"
                                              method="get" class="flex-grow-1 max-w-300 min-w-100-mobile">
                                            @csrf
                                            <div class="input-group">
                                                <input type="search" name="order_search" class="form-control"
                                                       placeholder="{{ translate('Search by title') }}"
                                                       value="{{ request('order_search') }}">
                                                <div class="input-group-append search-submit">
                                                    <button type="submit">
                                                        <i class="fi fi-rr-search"></i>
                                                    </button>
                                                </div>
                                            </div>
                                        </form>
                                    </div>
                                    <div class="table-responsive">
                                        <table class="table table-hover table-borderless">
                                            <thead class="text-capitalize">
                                            <tr>
                                                <th>{{ translate('Serial') }}</th>
                                                <th>{{ translate('Title') }}</th>
                                                <th>{{ translate('Shipping Duration') }}</th>
                                                <th>
                                                    {{ translate('Cost') }} ({{ getCurrencySymbol(type: 'default') }})
                                                </th>
                                                <th class="text-center">{{ translate('Status') }}</th>
                                                <th class="text-center">{{ translate('Action') }}</th>
                                            </tr>
                                            </thead>
                                            <tbody>
                                            @foreach ($shippingMethods as $key => $method)
                                                <tr>
                                                    <th>{{ $key + 1 }}</th>
                                                    <td class="max-w-370 text-wrap">{{ $method['title'] }}</td>
                                                    <td>
                                                        {{ $method['duration'] }}
                                                    </td>
                                                    <td>
                                                        {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $method['cost']), currencyCode: getCurrencyCode(type: 'default')) }}
                                                    </td>
                                                    <td>
                                                        <form
                                                            action="{{ route($routeNames['status']) }}"
                                                            method="post" id="shipping-methods{{ $method['id'] }}-form" class="no-reload-form">
                                                            @csrf
                                                            <input type="hidden" name="id"
                                                                   value="{{ $method['id'] }}">
                                                            <label class="switcher mx-auto" for="shipping-methods{{ $method['id'] }}">
                                                                <input
                                                                    class="switcher_input custom-modal-plugin"
                                                                    type="checkbox" value="1" name="status"
                                                                    id="shipping-methods{{ $method['id'] }}"
                                                                    {{ $method->status == 1 ? 'checked' : '' }}
                                                                    data-modal-type="input-change-form"
                                                                    data-modal-form="#shipping-methods{{ $method['id'] }}-form"
                                                                    data-on-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/category-status-on.png') }}"
                                                                    data-off-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/category-status-off.png') }}"
                                                                    data-on-title="{{ translate('Want to Turn ON :item', ['item' => translate('Shipping Method')]) . '?' }}"
                                                                    data-off-title="{{ translate('Want to Turn OFF :item', ['item' => translate('Shipping Method')]) . '?' }}"
                                                                    data-on-message="<p>{{ translate('Shows this shipping method at checkout in the app and website.') }}</p>"
                                                                    data-off-message="<p>{{ translate('Hides this shipping method from checkout in the app and website.') }}</p>"
                                                                    data-on-button-text="{{ translate('Turn On') }}"
                                                                    data-off-button-text="{{ translate('Turn Off') }}">
                                                                <span class="switcher_control"></span>
                                                            </label>
                                                        </form>
                                                    </td>
                                                    <td>
                                                        <div class="d-flex justify-content-center gap-3">
                                                            <a class="btn btn-outline-info icon-btn edit"
                                                               title="{{ translate('Edit') }}"
                                                               href="{{ route($routeNames['update'], [$method['id']]) }}">
                                                                <i class="fi fi-sr-pencil"></i>
                                                            </a>
                                                            <a title="{{ translate('Delete') }}"
                                                               class="btn btn-outline-danger icon-btn delete-data"
                                                               data-action="{{ route($routeNames['delete']) }}"
                                                               data-id="{{ $method['id'] }}">
                                                                <i class="fi fi-rr-trash"></i>
                                                            </a>
                                                        </div>
                                                    </td>
                                                </tr>
                                            @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                    <div class="table-responsive">
                                        <div class="d-flex justify-content-lg-end">
                                            {{ $shippingMethods->links() }}
                                        </div>
                                    </div>
                                    @if ($shippingMethods->count() == 0)
                                        @include('layouts.admin.partials._empty-state', [
                                            'text' => 'No shipping method found',
                                            'image' => 'default',
                                        ])
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div id="update_category_shipping_cost" @style(['display: none' => $shippingType !== 'category_wise'])>
                    <div class="card shadow-2 category-cost-card">
                        <div class="card-body">
                            <div class="d-flex flex-column gap-20">
                                <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap">
                                    <div class="min-w-0">
                                        <h4 class="mb-1 d-flex align-items-center gap-2">
                                            {{ translate('Category wise shipping cost') }}
                                            <span class="badge text-dark bg-body-secondary fw-semibold rounded-50">{{ $allCategoryShippingCost->total() }}</span>
                                        </h4>
                                        <p class="mb-0 fs-12 text-muted">
                                            {{ translate('Changes to a cost are saved as you type.') }}
                                        </p>
                                    </div>
                                    <div class="d-flex align-items-center gap-3 flex-wrap">
                                        <div class="input-group category-cost-bulk">
                                            <span class="input-group-text">{{ translate('Set all') }}</span>
                                            <span class="input-group-text">{{ getCurrencySymbol(currencyCode: getCurrencyCode()) }}</span>
                                            <input type="number" min="0" step="0.01" class="form-control"
                                                   id="category-cost-bulk-value" placeholder="{{ translate('Ex') }}: 50">
                                            <button class="btn btn-outline-primary" type="button" id="category-cost-bulk-apply">
                                                {{ translate('Apply') }}
                                            </button>
                                        </div>
                                        <form action="{{route($routeNames['self'])}}" method="get" class="category-cost-search">
                                            <div class="input-group">
                                                <input type="search" name="category_search" class="form-control"
                                                       placeholder="{{ translate('Search by category name') }}"
                                                       value="{{ request('category_search') }}">
                                                <div class="input-group-append search-submit">
                                                    <button type="submit">
                                                        <i class="fi fi-rr-search"></i>
                                                    </button>
                                                </div>
                                            </div>
                                        </form>
                                    </div>
                                </div>

                                <div class="table-responsive category-cost-scroll" id="category-cost-form"
                                     data-action="{{ route($routeNames['category_store']) }}">
                                    <table class="table table-hover table-borderless align-middle category-cost-table">
                                        <thead class="text-capitalize">
                                        <tr>
                                            <th>{{ translate('SL') }}</th>
                                            <th>{{ translate('Category Name') }}</th>
                                            <th>
                                                {{ translate('Shipping Cost') }} ({{ getCurrencySymbol(currencyCode: getCurrencyCode()) }})
                                            </th>
                                            <th class="text-center">
                                                <div class="d-flex justify-content-center gap-1">
                                                    <span>{{ translate('Multiply by quantity') }}</span>
                                                    <span class="trx-y-2" data-bs-toggle="tooltip" data-bs-placement="top"
                                                          data-bs-title="{{ translate('Charges the cost once per item instead of once per order.') }}">
                                                        <img src="{{ dynamicAsset(path: 'public/assets/back-end/img/info-circle.svg') }}" alt="">
                                                    </span>
                                                </div>
                                            </th>
                                        </tr>
                                        </thead>
                                        <tbody>
                                        @foreach ($allCategoryShippingCost as $key => $item)
                                            <tr class="category-cost-row" data-category-id="{{ $item->category_id }}">
                                                <td>{{ $allCategoryShippingCost->firstItem() + $key }}</td>
                                                <td>
                                                    <div class="d-flex align-items-center gap-2">
                                                        <img class="rounded-circle aspect-1 flex-shrink-0" width="32" height="32"
                                                             src="{{ getStorageImages(path: $item->category?->icon_full_url, type: 'backend-category') }}"
                                                             alt="">
                                                        <div class="min-w-0">
                                                            <div class="category-cost-name" title="{{ $item->category?->name }}">
                                                                {{ $item->category?->name ?? translate('Category not found') }}
                                                            </div>
                                                            <div class="fs-12 text-body">{{ translate('ID') }} : #{{ $item->category_id }}</div>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div class="input-group category-cost-input">
                                                        <span class="input-group-text">{{ getCurrencySymbol(currencyCode: getCurrencyCode()) }}</span>
                                                        <input type="number" class="form-control category-cost-value"
                                                               min="0" step="0.01"
                                                               placeholder="{{ translate('Ex') }}: 50"
                                                               value="{{ usdToDefaultCurrency(amount: $item->cost) }}">
                                                    </div>
                                                </td>
                                                <td>
                                                    <div class="d-flex justify-content-center align-items-center">
                                                        <input class="form-check-input checkbox--input category-cost-multiply"
                                                               type="checkbox" value="1"
                                                            {{ $item->multiply_qty == 1 ? 'checked' : '' }}>
                                                    </div>
                                                </td>
                                            </tr>
                                        @endforeach
                                        </tbody>
                                    </table>
                                </div>

                                <div class="table-responsive">
                                    <div class="d-flex justify-content-lg-end">
                                        {{ $allCategoryShippingCost->links() }}
                                    </div>
                                </div>

                                @if ($allCategoryShippingCost->count() == 0)
                                    @include('layouts.admin.partials._empty-state', [
                                        'text' => 'No category found',
                                        'image' => 'default',
                                    ])
                                @endif
                            </div>
                        </div>
                    </div>
                </div>

                <div class="bg-section rounded-10 p-20 text-center" id="product_wise_note"
                     @style(['display: none' => in_array($shippingType, ['order_wise', 'category_wise'], true)])>
                    <img width="60" class="rounded-circle aspect-1 mb-3"
                         src="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/product-wise-shipping.png') }}"
                         alt="">
                    <h3 class="mb-2">{{ translate('You are currently using the product wise shipping method') }}</h3>
                    <p>{{ translate('Update the delivery cost for each product on the product page.') }}
                    </p>
                </div>
            </div>
        </div>
    </div>

    @include("layouts.admin.partials.offcanvas._shipping-method")

    <span id="order-wise-shipping-method-delete-content" data-sure="{{ translate('Are you sure you want to delete this :item', ['item' => translate('Order wise shipping method')]) }}?" data-text="{{ translate('Once deleted') }}, {{ translate('Removes this shipping option from checkout.') }}" data-confirm="{{ translate('Yes, Delete it') }}" data-cancel="Cancel" aria-hidden="true"></span>

    {{-- ===================== DELIVERY OPTIONS ===================== --}}
    <div class="card mt-3" id="delivery-options-section">
        <div class="card-body">
            <div class="mb-4">
                <h3 class="text-capitalize">{{ translate('Delivery Options') }}</h3>
                <p class="mb-0 fs-12">
                    {{ translate('Define delivery types shown at checkout (e.g. Instant Delivery, Door Delivery). Each option shows the customer an estimated arrival day and time.') }}
                </p>
            </div>

            {{-- Add form --}}
            <div class="card card-sm shadow-2 mb-4">
                <div class="card-body">
                    <h4 class="mb-3 text-capitalize">{{ translate('Add Delivery Option') }}</h4>
                    <form action="{{ route($routeNames['delivery_option_store']) }}" method="post"
                          class="form-advance-validation non-ajax-form-validate" novalidate>
                        @csrf
                        <div class="p-20 bg-section rounded mb-20">
                            <div class="row g-3">
                                <div class="col-xl-4 col-md-6">
                                    <div class="form-group mb-0">
                                        <label class="form-label text-capitalize" for="do_name">
                                            {{ translate('Name') }} <span class="text-danger">*</span>
                                            <span class="tooltip-icon" data-bs-toggle="tooltip" data-bs-placement="right"
                                                  data-bs-title="{{ translate('Shown to the customer at checkout, e.g. Instant Delivery') }}">
                                                <i class="fi fi-sr-info"></i>
                                            </span>
                                        </label>
                                        <input type="text" name="do_name" id="do_name" class="form-control" maxlength="100"
                                               placeholder="{{ translate('e.g. Instant Delivery') }}" required>
                                    </div>
                                </div>
                                <div class="col-xl-4 col-md-6">
                                    <div class="form-group mb-0">
                                        <label class="form-label text-capitalize" for="do_description">
                                            {{ translate('Description') }}
                                            <span class="tooltip-icon" data-bs-toggle="tooltip" data-bs-placement="right"
                                                  data-bs-title="{{ translate('Short subtitle shown below the name at checkout') }}">
                                                <i class="fi fi-sr-info"></i>
                                            </span>
                                        </label>
                                        <input type="text" name="do_description" id="do_description" class="form-control" maxlength="255"
                                               placeholder="{{ translate('e.g. Same day delivery') }}">
                                    </div>
                                </div>
                                <div class="col-xl-4 col-md-6">
                                    <div class="form-group mb-0">
                                        <label class="form-label text-capitalize" for="do_cost">
                                            {{ translate('Delivery Fee') }} ({{ getCurrencySymbol(type: 'default') }})
                                            <span class="text-danger">*</span>
                                        </label>
                                        <input type="number" name="do_cost" id="do_cost" class="form-control" min="0" step="0.01"
                                               placeholder="0.00" required>
                                    </div>
                                </div>
                                <div class="col-xl-3 col-md-6">
                                    <div class="form-group mb-0">
                                        <label class="form-label text-capitalize" for="do_processing_hours">
                                            {{ translate('Processing Hours') }} <span class="text-danger">*</span>
                                            <span class="tooltip-icon" data-bs-toggle="tooltip" data-bs-placement="right"
                                                  data-bs-title="{{ translate('Hours needed to prepare the order before it ships') }}">
                                                <i class="fi fi-sr-info"></i>
                                            </span>
                                        </label>
                                        <input type="number" name="do_processing_hours" id="do_processing_hours" class="form-control"
                                               min="0" max="720" placeholder="2" value="0" required>
                                    </div>
                                </div>
                                <div class="col-xl-3 col-md-6">
                                    <div class="form-group mb-0">
                                        <label class="form-label text-capitalize" for="do_duration_days">
                                            {{ translate('Transit Days') }} <span class="text-danger">*</span>
                                            <span class="tooltip-icon" data-bs-toggle="tooltip" data-bs-placement="right"
                                                  data-bs-title="{{ translate('Calendar days in transit after the order is dispatched') }}">
                                                <i class="fi fi-sr-info"></i>
                                            </span>
                                        </label>
                                        <input type="number" name="do_duration_days" id="do_duration_days" class="form-control"
                                               min="0" max="30" placeholder="1" value="1" required>
                                    </div>
                                </div>
                                <div class="col-xl-3 col-md-6">
                                    <div class="form-group mb-0">
                                        <label class="form-label text-capitalize" for="do_cutoff_time">
                                            {{ translate('Order Cutoff Time') }} <span class="text-danger">*</span>
                                            <span class="tooltip-icon" data-bs-toggle="tooltip" data-bs-placement="right"
                                                  data-bs-title="{{ translate('Orders placed before this time are processed today; after it, processing starts tomorrow') }}">
                                                <i class="fi fi-sr-info"></i>
                                            </span>
                                        </label>
                                        <input type="time" name="do_cutoff_time" id="do_cutoff_time" class="form-control"
                                               value="23:59" required>
                                    </div>
                                </div>
                                <div class="col-xl-3 col-md-6">
                                    <div class="form-group mb-0">
                                        <label class="form-label text-capitalize" for="do_sort_order">
                                            {{ translate('Sort Order') }}
                                            <span class="tooltip-icon" data-bs-toggle="tooltip" data-bs-placement="right"
                                                  data-bs-title="{{ translate('Lower numbers appear first at checkout') }}">
                                                <i class="fi fi-sr-info"></i>
                                            </span>
                                        </label>
                                        <input type="number" name="do_sort_order" id="do_sort_order" class="form-control"
                                               min="0" placeholder="0" value="0">
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="d-flex justify-content-end gap-3">
                            <button type="reset" class="btn btn-secondary px-4 w-120">{{ translate('Reset') }}</button>
                            <button type="submit" class="btn btn-primary px-4 w-120">
                                <i class="fi fi-sr-disk"></i> {{ translate('Save') }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            {{-- List --}}
            <div class="card shadow-2">
                <div class="card-body">
                    <h4 class="text-capitalize mb-3">
                        {{ translate('Delivery Options List') }}
                        <span class="badge text-dark bg-body-secondary fw-semibold rounded-50">{{ $deliveryOptions->count() }}</span>
                    </h4>
                    @if($deliveryOptions->count())
                        <div class="table-responsive">
                            <table class="table table-hover table-borderless align-middle">
                                <thead class="text-capitalize">
                                    <tr>
                                        <th>#</th>
                                        <th>{{ translate('Name') }}</th>
                                        <th>{{ translate('Description') }}</th>
                                        <th>{{ translate('Fee') }} ({{ getCurrencySymbol(type: 'default') }})</th>
                                        <th>{{ translate('Processing Hrs') }}</th>
                                        <th>{{ translate('Transit Days') }}</th>
                                        <th>{{ translate('Cutoff Time') }}</th>
                                        <th class="text-center">{{ translate('Status') }}</th>
                                        <th class="text-center">{{ translate('Action') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                @foreach($deliveryOptions as $i => $do)
                                    <tr>
                                        <th>{{ $i + 1 }}</th>
                                        <td class="fw-semibold">{{ $do->name }}</td>
                                        <td class="text-muted fs-12">{{ $do->description ?? '-' }}</td>
                                        <td>{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $do->cost), currencyCode: getCurrencyCode(type: 'default')) }}</td>
                                        <td>{{ $do->processing_hours }}h</td>
                                        <td>{{ $do->duration_days }}d</td>
                                        <td>{{ \Illuminate\Support\Carbon::createFromFormat('H:i:s', $do->cutoff_time)->format('h:i A') }}</td>
                                        <td class="text-center">
                                            <label class="switcher mx-auto" for="do-status-{{ $do->id }}">
                                                <input class="switcher_input do-status-toggle"
                                                       type="checkbox" id="do-status-{{ $do->id }}"
                                                       data-id="{{ $do->id }}"
                                                       data-url="{{ route($routeNames['delivery_option_status']) }}"
                                                       {{ $do->status ? 'checked' : '' }}>
                                                <span class="switcher_control"></span>
                                            </label>
                                        </td>
                                        <td>
                                            <div class="d-flex justify-content-center gap-2">
                                                <button class="btn btn-outline-info icon-btn"
                                                        title="{{ translate('Edit') }}"
                                                        data-bs-toggle="modal"
                                                        data-bs-target="#do-edit-modal-{{ $do->id }}">
                                                    <i class="fi fi-sr-pencil"></i>
                                                </button>
                                                <form action="{{ route($routeNames['delivery_option_delete']) }}"
                                                      method="post" onsubmit="return confirm('{{ translate('Delete this delivery option?') }}')">
                                                    @csrf @method('DELETE')
                                                    <input type="hidden" name="id" value="{{ $do->id }}">
                                                    <button class="btn btn-outline-danger icon-btn" type="submit" title="{{ translate('Delete') }}">
                                                        <i class="fi fi-rr-trash"></i>
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>

                                    {{-- Edit Modal --}}
                                    <div class="modal fade" id="do-edit-modal-{{ $do->id }}" tabindex="-1" aria-hidden="true">
                                        <div class="modal-dialog modal-lg">
                                            <div class="modal-content">
                                                <div class="modal-header">
                                                    <h5 class="modal-title text-capitalize">{{ translate('Edit Delivery Option') }}</h5>
                                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                </div>
                                                <form action="{{ route($routeNames['delivery_option_update'], $do->id) }}"
                                                      method="post">
                                                    @csrf
                                                    <div class="modal-body">
                                                        <div class="row g-3">
                                                            <div class="col-md-6">
                                                                <label class="form-label text-capitalize">{{ translate('Name') }} <span class="text-danger">*</span></label>
                                                                <input type="text" name="do_name" class="form-control" maxlength="100"
                                                                       value="{{ $do->name }}" required>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label text-capitalize">{{ translate('Description') }}</label>
                                                                <input type="text" name="do_description" class="form-control" maxlength="255"
                                                                       value="{{ $do->description }}">
                                                            </div>
                                                            <div class="col-md-4">
                                                                <label class="form-label text-capitalize">{{ translate('Delivery Fee') }} ({{ getCurrencySymbol(type: 'default') }}) <span class="text-danger">*</span></label>
                                                                <input type="number" name="do_cost" class="form-control" min="0" step="0.01"
                                                                       value="{{ usdToDefaultCurrency(amount: $do->cost) }}" required>
                                                            </div>
                                                            <div class="col-md-4">
                                                                <label class="form-label text-capitalize">{{ translate('Processing Hours') }} <span class="text-danger">*</span></label>
                                                                <input type="number" name="do_processing_hours" class="form-control"
                                                                       min="0" max="720" value="{{ $do->processing_hours }}" required>
                                                            </div>
                                                            <div class="col-md-4">
                                                                <label class="form-label text-capitalize">{{ translate('Transit Days') }} <span class="text-danger">*</span></label>
                                                                <input type="number" name="do_duration_days" class="form-control"
                                                                       min="0" max="30" value="{{ $do->duration_days }}" required>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label text-capitalize">{{ translate('Order Cutoff Time') }} <span class="text-danger">*</span></label>
                                                                <input type="time" name="do_cutoff_time" class="form-control"
                                                                       value="{{ \Illuminate\Support\Carbon::createFromFormat('H:i:s', $do->cutoff_time)->format('H:i') }}" required>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label text-capitalize">{{ translate('Sort Order') }}</label>
                                                                <input type="number" name="do_sort_order" class="form-control"
                                                                       min="0" value="{{ $do->sort_order }}">
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <div class="modal-footer">
                                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{{ translate('Cancel') }}</button>
                                                        <button type="submit" class="btn btn-primary">
                                                            <i class="fi fi-sr-disk"></i> {{ translate('Update') }}
                                                        </button>
                                                    </div>
                                                </form>
                                            </div>
                                        </div>
                                    </div>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        @include('layouts.admin.partials._empty-state', ['text' => 'No delivery options added yet', 'image' => 'default'])
                    @endif
                </div>
            </div>
        </div>
    </div>
    {{-- =================== END DELIVERY OPTIONS =================== --}}
@endsection

@push('script')
    <script src="{{ dynamicAsset(path: 'public/assets/new/back-end/js/shipping-method.js') }}"></script>
    <script>
        "use strict";
        // Status toggle for delivery options (AJAX, no page reload)
        document.querySelectorAll('.do-status-toggle').forEach(function (el) {
            el.addEventListener('change', function () {
                const id  = this.dataset.id;
                const url = this.dataset.url;
                const val = this.checked ? 1 : 0;
                fetch(url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    },
                    body: JSON.stringify({ id: id, status: val }),
                }).catch(() => { this.checked = !this.checked; });
            });
        });
    </script>
@endpush
