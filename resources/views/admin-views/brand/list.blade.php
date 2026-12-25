@extends('layouts.admin.app')

@section('title', translate('Brand List'))

@section('content')
    <div class="content container-fluid">
        <div class="mb-3">
            <h2 class="h1 mb-0 d-flex align-items-center gap-2">
                <img width="20" src="{{ dynamicAsset(path: 'public/assets/new/back-end/img/brand.png') }}" alt="">
                {{ translate('Brand Setup') }}
            </h2>
        </div>

        <div class="row mt-20">
            <div class="col-md-12">
                <div class="card">
                    <div class="card-body d-flex flex-column gap-20">
                        <div class="d-flex justify-content-between align-items-center gap-20 flex-wrap">
                            <h3 class="mb-0">
                                {{ translate('Brand List') }}
                                <span class="badge text-dark bg-body-secondary fw-semibold rounded-50">
                                    {{ $brands->total() }}
                                </span>
                            </h3>
                            <div class="d-flex flex-wrap gap-3 align-items-stretch">
                                <form action="{{ url()->current() }}" method="GET">
                                    <div class="input-group flex-grow-1 max-w-280">
                                        <input id="datatableSearch_" type="search" name="searchValue" class="form-control"
                                            placeholder="{{ translate('Search by brand name') }}"
                                            aria-label="{{ translate('Search by brand name') }}"
                                            value="{{ request('searchValue') }}" >
                                        <div class="input-group-append search-submit">
                                            <button type="submit">
                                                <i class="fi fi-rr-search"></i>
                                            </button>
                                        </div>
                                    </div>
                                </form>
                                <div class="dropdown">
                                    <a type="button" class="btn btn-outline-primary"
                                        href="{{ route('admin.retail.brand.export', ['searchValue' => request('searchValue')]) }}">
                                        <i class="fi fi-sr-inbox-in"></i>
                                        <span class="fs-12">{{ translate('Export') }}</span>
                                    </a>
                                </div>
                                <button class="btn btn-primary" title="{{ translate('Add') }}"
                                        data-bs-toggle="offcanvas" href="#brandAddOffcanvas"
                                > + {{ translate('Add New') }}</button>
                            </div>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-hover table-borderless align-middle">
                                <thead class="text-capitalize">
                                    <tr>
                                        <th>{{ translate('Serial') }}</th>
                                        <th>{{ translate('Brand Name') }}</th>
                                        <th class="text-center">{{ translate('Total Product') }}</th>
                                        <th class="text-center">{{ translate('Total Order') }}</th>
                                        <th class="text-center">{{ translate('Status') }}</th>
                                        <th class="text-center">{{ translate('Action') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                @if(count($brands) > 0)
                                    @foreach ($brands as $key => $brand)
                                        <tr>
                                            <td>{{ $brands->firstItem() + $key }}</td>
                                            <td>
                                                <div class="d-flex gap-2 align-items-center">
                                                    <div class="avatar-60 d-flex align-items-center rounded">
                                                        <img class="img-fluid h-100 object-fit-cover w-100 rounded" alt=""
                                                            src="{{ getStorageImages(path: $brand->image_full_url, type: 'backend-brand') }}">
                                                    </div>

                                                    <div class="overflow-hidden max-w-200">
                                                        <div class="fs-14 line-1 max-w-200 text-truncate" data-bs-toggle="tooltip"
                                                            data-bs-placement="right" aria-label="{{ $brand['name'] }}"
                                                            data-bs-title="{{ $brand['name'] }}">{{ $brand['name'] }}</div>
                                                        <span class="fs-12 opacity-70">ID #{{ $brand['id'] }}</span>
                                                    </div>
                                                </div>
                                            </td>
                                            <td class="text-center">{{ $brand['brand_all_products_count'] }}</td>
                                            <td class="text-center">
                                                {{ $brand['brand_product_order_details_count'] }}</td>
                                            <td>
                                                <form action="{{ route('admin.retail.brand.status-update') }}" method="post"
                                                    id="brand-status{{ $brand['id'] }}-form" class="no-reload-form">
                                                    @csrf
                                                    <input type="hidden" name="id" value="{{ $brand['id'] }}">
                                                    <label class="switcher mx-auto" for="brand-status{{ $brand['id'] }}">
                                                        <input class="switcher_input custom-modal-plugin" type="checkbox"
                                                            value="1" name="status"
                                                            id="brand-status{{ $brand['id'] }}"
                                                            {{ $brand['status'] == 1 ? 'checked' : '' }}
                                                            data-modal-type="input-change-form" data-reload="true"
                                                            data-modal-form="#brand-status{{ $brand['id'] }}-form"
                                                            data-on-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/brand-status-on.png') }}"
                                                            data-off-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/brand-status-off.png') }}"
                                                            data-on-title = "{{ translate('Want to Turn ON') . ' ' . $brand['name'] . ' ' . translate('Status') }}"
                                                            data-off-title = "{{ translate('Want to Turn OFF') . ' ' . $brand['name'] . ' ' . translate('Status') }}"
                                                            data-on-message = "<p>{{ translate('Shows this brand on the website and app.') }}</p>"
                                                            data-off-message = "<p>{{ translate('Hides this brand on the website and app.') }}</p>"
                                                            data-on-button-text="{{ translate('Turn On') }}"
                                                            data-off-button-text="{{ translate('Turn Off') }}">
                                                        <span class="switcher_control"></span>
                                                    </label>
                                                </form>
                                            </td>
                                            <td>
                                                <div class="d-flex justify-content-center gap-3">
                                                    <a class="btn btn-outline-success icon-btn brand-view-trigger"
                                                       id="brand-view-button-{{ $brand['id'] }}"
                                                       title="{{ translate('View') }}"
                                                       data-bs-toggle="offcanvas" href="#brandViewOffcanvas"
                                                       data-brand-id="{{ $brand['id'] }}"
                                                       data-name="{{ $brand['name'] }}"
                                                       data-image="{{ getStorageImages(path: $brand->image_full_url, type: 'backend-brand') }}"
                                                       data-status="{{ $brand['status'] == 1 ? 1 : 0 }}"
                                                       data-product-count="{{ $brand['brand_all_products_count'] }}"
                                                       data-alt-text="{{ $brand['image_alt_text'] }}"
                                                       data-created-at="{{ !empty($brand['created_at']) ? \Carbon\Carbon::parse($brand['created_at'])->format('d M, Y | g:i A') : '' }}"
                                                       data-updated-at="{{ !empty($brand['updated_at']) ? \Carbon\Carbon::parse($brand['updated_at'])->format('d M, Y | g:i A') : '' }}"
                                                       data-meta-title="{{ $brand?->seo?->title }}"
                                                       data-meta-description="{{ $brand?->seo?->description }}"
                                                       @if (!empty($brand?->seo?->image_full_url))
                                                           data-meta-image="{{ getStorageImages(path: $brand?->seo?->image_full_url, type: 'backend-banner') }}"
                                                       @endif>
                                                        <i class="fi fi-sr-eye"></i>
                                                    </a>
                                                    <a class="btn btn-outline-info icon-btn brand-edit-trigger"
                                                       id="brand-edit-button-{{ $brand['id'] }}"
                                                       title="{{ translate('Edit') }}"
                                                       href="{{ route('admin.retail.brand.edit-form', ['id' => $brand['id']]) }}">
                                                        <i class="fi fi-sr-pencil"></i>
                                                    </a>
                                                    <a class="btn btn-outline-danger icon-btn brand-delete-trigger"
                                                       id="brand-delete-button-{{ $brand['id'] }}"
                                                       data-bs-toggle="modal" data-bs-target="#brandDeleteModal"
                                                       data-brand-id="{{ $brand['id'] }}"
                                                       data-product-count="{{ $brand['brand_all_products_count'] }}"
                                                       data-text="{{ translate('There were :count products under this brand. Please update their brand from the below list before deleting this one.', ['count' => $brand['brand_all_products_count']]) }}">
                                                        <i class="fi fi-rr-trash"></i>
                                                    </a>
                                                </div>
                                            </td>
                                        </tr>
                                    @endforeach
                                @endif
                                </tbody>
                            </table>
                        </div>

                        <div class="table-responsive mt-4">
                            <div class="d-flex justify-content-lg-end">
                                {{ $brands->links() }}
                            </div>
                        </div>
                        @if (count($brands) == 0)
                            @include(
                                'layouts.admin.partials._empty-state',
                                ['text' => 'no_brand_found'],
                                ['image' => 'default']
                            )
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
    <span id="route-admin-brand-delete" data-url="{{ route('admin.retail.brand.delete') }}"></span>
    <span id="route-admin-brand-status-update" data-url="{{ route('admin.retail.brand.status-update') }}"></span>
    <span id="get-brands"
          data-brands="{{ json_encode(['data' => collect($brands->items())->map(fn ($brand) => ['id' => $brand['id'], 'name' => $brand['name']])->values()]) }}"></span>
    @include("admin-views.brand.partials._select-brand-delete-modal")
    @include("admin-views.brand.offcanvas._brand-view")
    <div id="brand-edit-host" data-error-message="{{ translate('Something went wrong') }}"></div>
    @include("admin-views.brand.partials._delete-modal")
    @include("admin-views.brand.offcanvas._brand-add")

@endsection

@push('script')
    <script src="{{ dynamicAsset(path: 'public/assets/backend/admin/js/products/brand-offcanvas.js') }}"></script>
@endpush
