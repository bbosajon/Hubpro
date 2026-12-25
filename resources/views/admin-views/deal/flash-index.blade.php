@php
    use Carbon\Carbon;
    use Illuminate\Support\Facades\Session;
@endphp
@extends('layouts.admin.app')

@section('title', translate('Flash deal'))

@section('content')
    @php($direction = Session::get('direction'))
    <div class="content container-fluid">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <h2 class="h1 mb-0 text-capitalize d-flex align-items-center gap-2">
                <img width="20" src="{{ dynamicAsset(path: 'public/assets/back-end/img/flash_deal.png') }}" alt="">
                {{ translate('Flash Deals') }}
            </h2>
            <div class="d-flex flex-wrap gap-3 align-items-center">
                <button class="btn btn-secondary min-w-200" data-bs-toggle="modal" data-bs-target="#prioritySetModal">
                <span data-bs-toggle="tooltip"
                      data-bs-title="Now you can set priority of products.">{{ translate('Product Priority Setup') }}</span>
                </button>
                <a class="btn btn-primary min-w-200" href="{{ route('admin.retail.deal.flash-add') }}">
                    + {{ translate('Create Flash Deals') }}
                </a>
            </div>
        </div>

        <div class="row mt-20">
            <div class="col-md-12">
                <div class="card">
                    <div class="px-3 py-4 d-flex justify-content-between align-items-center gap-20 flex-wrap">
                        <h3 class="mb-0 text-capitalize d-flex gap-2">
                            {{ translate('Flash deal table') }}
                            <span
                                class="badge text-dark bg-body-secondary fw-semibold rounded-50">{{ $flashDeals->total() }}</span>
                        </h3>
                        <div class="flex-grow-1 max-w-300 min-w-100-mobile">
                            <form action="{{ url()->current() }}" method="GET">
                                <div class="input-group">
                                    <input id="datatableSearch_" type="search" name="searchValue" class="form-control"
                                        placeholder="{{ translate('Search by title') }}" aria-label="{{ translate('Search by title') }}"
                                        value="{{ request('searchValue') }}">
                                    <span id="clearBtn"
                                        style="position: absolute; top: 50%; right: 3rem; transform: translateY(-50%);  cursor: pointer;  font-size: 1.25rem; font-weight: bold; color: #555; {{ request('searchValue') ? '' : 'display:none;' }}">
                                        &times;
                                    </span>

                                    <div class="input-group-append search-submit">
                                        <button type="submit">
                                            <i class="fi fi-rr-search"></i>
                                        </button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table id="datatable" style="text-align: {{ $direction === 'rtl' ? 'right' : 'left' }};"
                            class="table table-hover table-borderless table-thead-bordered align-middle">
                            <thead class="text-capitalize">
                                <tr>
                                    <th>{{ translate('Serial') }}</th>
                                    <th>{{ translate('Title') }}</th>
                                    <th>{{ translate('Duration') }}</th>
                                    <th>{{ translate('Status') }}</th>
                                    <th class="text-center">{{ translate('Active Products') }}</th>
                                    <th class="text-center">{{ translate('Publish') }}</th>
                                    <th class="text-center">{{ translate('Action') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($flashDeals as $key => $deal)
                                    <tr>
                                        <td>{{ $flashDeals->firstItem() + $key }}</td>
                                        <td class="max-w-250 text-truncate"><span class="font-weight-semibold">{{ $deal['title'] }}</span></td>
                                        <td>{{ date('d-M-y', strtotime($deal['start_date'])) . '-' . ' ' }}
                                            {{ date('d-M-y', strtotime($deal['end_date'])) }}</td>
                                        <td>
                                            @if (Carbon::parse($deal['end_date'])->endOfDay()->isPast())
                                                <span class="badge text-bg-danger badge-danger">{{ translate('Expired') }}
                                                </span>
                                            @else
                                                <span class="badge text-bg-success badge-success">
                                                    {{ translate('Active') }} </span>
                                            @endif
                                        </td>
                                        <td class="text-center">{{ $deal->products_count }}</td>
                                            <?php
                                            $isExpired = \Carbon\Carbon::parse($deal['end_date'])->endOfDay()->isPast();
                                            ?>
                                        <td>
                                            <form action="{{ route('admin.retail.deal.status-update') }}" method="post"
                                                id="flash-deal-status{{ $deal['id'] }}-form" >
                                                @csrf
                                                <input type="hidden" name="id" value="{{ $deal['id'] }}">
                                                <label class="switcher mx-auto"
                                                    for="flash-deal-status{{ $deal['id'] }}"  @if($isExpired) data-bs-toggle="tooltip"
                                                       data-bs-placement="top"
                                                       title="{{ translate('This deal has expired and cannot be updated.') }}"
                                                    @endif>
                                                    <input class="switcher_input custom-modal-plugin" type="checkbox"
                                                        value="1" name="status"
                                                        id="flash-deal-status{{ $deal['id'] }}"
                                                        {{ $deal['status'] == 1 ? 'checked' : '' }}
                                                           {{ $isExpired ? 'disabled' : '' }}
                                                        data-modal-type="input-change-form"
                                                        data-modal-form="#flash-deal-status{{ $deal['id'] }}-form"
                                                        data-on-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/flash-deal-status-on.png') }}"
                                                        data-off-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/flash-deal-status-off.png') }}"
                                                        data-on-title = "{{ translate('Want to Turn ON :item', ['item' => translate('Flash Deal Status')]) . '?' }}"
                                                        data-off-title = "{{ translate('Want to Turn OFF :item', ['item' => translate('Flash Deal Status')]) . '?' }}"
                                                        data-on-message = "<p>{{ translate('Shows this flash sale on the website and app.') }}</p>"
                                                        data-off-message = "<p>{{ translate('Hides this flash sale on the website and app.') }}</p>"
                                                        data-on-button-text="{{ translate('Turn On') }}"
                                                        data-off-button-text="{{ translate('Turn Off') }}">
                                                    <span class="switcher_control"></span>
                                                </label>
                                            </form>
                                        </td>
                                        <td class="text-center">
                                            <div class="d-flex align-items-center justify-content-center gap-10">
                                                <a class="h-30 d-flex gap-2 text-capitalize align-items-center btn btn-outline-info"
                                                    href="{{ route('admin.retail.deal.add-product', [$deal['id']]) }}">
                                                    <i class="fi fi-sr-plus fs-10"></i>
                                                    {{ translate('Add Product') }}
                                                </a>
                                                <a title="{{ translate('Edit') }}"
                                                    href="{{ route('admin.retail.deal.update', [$deal['id']]) }}"
                                                    class="btn btn-outline-primary icon-btn edit">
                                                    <i class="fi fi-sr-pencil"></i>
                                                </a>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="table-responsive mt-4">
                        <div class="px-4 d-flex justify-content-lg-end">
                            {{ $flashDeals->links() }}
                        </div>
                    </div>

                    @if (count($flashDeals) == 0)
                        @include(
                            'layouts.admin.partials._empty-state',
                            ['text' => 'no_data_found'],
                            ['image' => 'default']
                        )
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="prioritySetModal" tabindex="-1" aria-labelledby="prioritySetModalLabel"
        aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form action="{{ route('admin.settings.business-settings.priority-setup.update-by-type') }}" method="post">
                    @csrf
                    <input type="hidden" name="type" value="flash_deal_priority">
                    <div class="modal-body px-sm-4 mb-sm-3">
                        <div class="d-flex align-items-center justify-content-between mb-4">
                            <h4 class="modal-title flex-grow-1 text-center text-capitalize" id="prioritySetModalLabel">
                                {{ translate('Priority settings') }}</h4>
                            <button type="button" class="btn-close border-0 btn-circle bg-section2 shadow-none"
                                data-bs-dismiss="modal" aria-label="Close">
                            </button>
                        </div>
                        <div class="d-flex gap-4 flex-column flash-deal">
                            <div class="d-flex gap-2 justify-content-between pb-3 border-bottom">
                                <div class="d-flex flex-column">
                                    <h3 class="text-capitalize">{{ translate('Use Default Sorting List') }}</h3>
                                    <div class="d-flex gap-2 align-items-center">
                                        <img width="14"
                                            src="{{ dynamicAsset(path: 'public/assets/back-end/img/icons/info.svg') }}"
                                            alt="">
                                        <span
                                            class="text-dark fs-12">{{ translate('Currently sorting this section based on first created products') }}</span>
                                    </div>
                                </div>
                                <label class="switcher">
                                    <input type="checkbox" class="switcher_input switcher-input-js"
                                        data-parent-class="flash-deal" data-from="default-sorting"
                                        {{ $flashDealPriority?->custom_sorting_status == 1 ? '' : 'checked' }}>
                                    <span class="switcher_control"></span>
                                </label>
                            </div>
                            <div class="">
                                <div class="d-flex gap-2 justify-content-between">
                                    <div class="d-flex flex-column">
                                        <h4 class="text-capitalize">{{ translate('Use Custom Sorting List') }}</h4>
                                        <div class="d-flex gap-2 align-items-center">
                                            <img width="14"
                                                src="{{ dynamicAsset(path: 'public/assets/back-end/img/icons/info.svg') }}"
                                                alt="">
                                            <span
                                                class="text-dark fs-12">{{ translate('You can sort this section in other ways') }}</span>
                                        </div>
                                    </div>
                                    <label class="switcher">
                                        <input type="checkbox" class="switcher_input switcher-input-js"
                                            name="custom_sorting_status" value="1" data-parent-class="flash-deal"
                                            data-from="custom-sorting"
                                            {{ isset($flashDealPriority?->custom_sorting_status) && $flashDealPriority?->custom_sorting_status == 1 ? 'checked' : '' }}>
                                        <span class="switcher_control"></span>
                                    </label>
                                </div>

                                <div
                                    class="custom-sorting-radio-list {{ isset($flashDealPriority?->custom_sorting_status) && $flashDealPriority?->custom_sorting_status == 1 ? '' : 'd--none' }}">
                                    <div class="border rounded p-3 d-flex flex-column gap-2 mt-4">

                                        <div class="d-flex gap-2 align-items-center">
                                            <input type="radio" class="show form-check-input radio--input"
                                                name="sort_by" value="latest_created"
                                                id="flash-deal-sort-by-latest-created"
                                                {{ isset($flashDealPriority?->sort_by) && $flashDealPriority?->sort_by == 'latest_created' ? 'checked' : '' }}>
                                            <label class="mb-0 cursor-pointer" for="flash-deal-sort-by-latest-created">
                                                {{ translate('Sort By Latest Created') }}
                                            </label>
                                        </div>

                                        <div class="d-flex gap-2 align-items-center">
                                            <input type="radio" class="show form-check-input radio--input"
                                                name="sort_by" value="first_created"
                                                id="flash-deal-sort-by-first-created"
                                                {{ isset($flashDealPriority?->sort_by) && $flashDealPriority?->sort_by == 'first_created' ? 'checked' : '' }}>
                                            <label class="mb-0 cursor-pointer" for="flash-deal-sort-by-first-created">
                                                {{ translate('Sort By First Created') }}
                                            </label>
                                        </div>

                                        <div class="d-flex gap-2 align-items-center">
                                            <input type="radio" class="show form-check-input radio--input"
                                                name="sort_by" value="most_order" id="flash-deal-sort-by-most-order"
                                                {{ isset($flashDealPriority?->sort_by) ? ($flashDealPriority?->sort_by == 'most_order' ? 'checked' : '') : 'checked' }}>
                                            <label class="mb-0 cursor-pointer" for="flash-deal-sort-by-most-order">
                                                {{ translate('Sort By Most Order') }}
                                            </label>
                                        </div>

                                        <div class="d-flex gap-2 align-items-center">
                                            <input type="radio" class="show form-check-input radio--input"
                                                name="sort_by" id="flash-deal-sort-by-reviews-count"
                                                value="reviews_count"
                                                {{ isset($flashDealPriority?->sort_by) && $flashDealPriority?->sort_by == 'reviews_count' ? 'checked' : '' }}>
                                            <label class="mb-0 cursor-pointer" for="flash-deal-sort-by-reviews-count">
                                                {{ translate('Sort By Reviews Count') }}
                                            </label>
                                        </div>

                                        <div class="d-flex gap-2 align-items-center">
                                            <input type="radio" class="show form-check-input radio--input"
                                                name="sort_by" id="flash-deal-sort-by-ratings" value="rating"
                                                {{ isset($flashDealPriority?->sort_by) && $flashDealPriority?->sort_by == 'rating' ? 'checked' : '' }}>
                                            <label class="mb-0 cursor-pointer" for="flash-deal-sort-by-ratings">
                                                {{ translate('Sort By Average Ratings') }}
                                            </label>
                                        </div>

                                        <div class="d-flex gap-2 align-items-center">
                                            <input type="radio" class="show form-check-input radio--input"
                                                name="sort_by" value="a_to_z" id="flash-deal-alphabetic-order"
                                                {{ isset($flashDealPriority?->sort_by) && $flashDealPriority?->sort_by == 'a_to_z' ? 'checked' : '' }}>
                                            <label class="mb-0 cursor-pointer text-capitalize"
                                                for="flash-deal-alphabetic-order">
                                                {{ translate('Sort by Alphabetical') }}
                                                ({{ 'A ' . translate('To') . ' Z' }})
                                            </label>
                                        </div>

                                        <div class="d-flex gap-2 align-items-center">
                                            <input type="radio" class="show form-check-input radio--input"
                                                name="sort_by" value="z_to_a" id="flash-deal-alphabetic-order-reverse"
                                                {{ isset($flashDealPriority?->sort_by) && $flashDealPriority?->sort_by == 'z_to_a' ? 'checked' : '' }}>
                                            <label class="mb-0 cursor-pointer text-capitalize"
                                                for="flash-deal-alphabetic-order-reverse">
                                                {{ translate('Sort by Alphabetical') }}
                                                ({{ 'Z ' . translate('To') . ' A' }})
                                            </label>
                                        </div>

                                    </div>

                                    <div class="border rounded p-3 d-flex flex-column gap-2 mt-3">
                                        <div class="d-flex gap-2 align-items-center">
                                            <input type="radio" name="out_of_stock_product" value="desc"
                                                class="check-box form-check-input radio--input"
                                                data-parent-class="flash-deal" id="show-in-last"
                                                {{ isset($flashDealPriority?->out_of_stock_product) && $flashDealPriority?->out_of_stock_product == 'desc' ? 'checked' : '' }}>
                                            <label class="mb-0 cursor-pointer" for="show-in-last">
                                                {{ translate('Show stock out products at the end of the list') }}
                                            </label>
                                        </div>
                                        <div class="d-flex gap-2 align-items-center">
                                            <input type="radio" name="out_of_stock_product" value="hide"
                                                class="check-box form-check-input radio--input"
                                                data-parent-class="flash-deal" id="remove-product"
                                                {{ isset($flashDealPriority?->out_of_stock_product) && $flashDealPriority?->out_of_stock_product == 'hide' ? 'checked' : '' }}>
                                            <label class="mb-0 cursor-pointer" for="remove-product">
                                                {{ translate('Remove Stock Out Products From The List') }}
                                            </label>
                                        </div>
                                        <div class="d-flex gap-2 align-items-center">
                                            <input type="radio" name="out_of_stock_product" value="default"
                                                data-parent-class="flash-deal" id="default"
                                                class="form-check-input radio--input"
                                                {{ isset($flashDealPriority?->out_of_stock_product) ? ($flashDealPriority?->out_of_stock_product == 'default' ? 'checked' : '') : 'checked' }}>
                                            <label class="mb-0 cursor-pointer" for="default">
                                                {{ translate('None') }}
                                            </label>
                                        </div>
                                    </div>

                                    <div class="border rounded p-3 d-flex flex-column gap-2 mt-3">
                                        <div class="d-flex gap-2 align-items-center">
                                            <input type="radio" name="temporary_close_sorting" value="desc"
                                                data-parent-class="flash-deal" id="flash-deal-temporary-close-last"
                                                class="form-check-input radio--input"
                                                {{ isset($flashDealPriority?->temporary_close_sorting) && $flashDealPriority?->temporary_close_sorting == 'desc' ? 'checked' : '' }}>
                                            <label class="mb-0 cursor-pointer" for="flash-deal-temporary-close-last">
                                                {{ translate('Show product at the end of the list if the store is temporarily off') }}
                                            </label>
                                        </div>
                                        <div class="d-flex gap-2 align-items-center">
                                            <input type="radio" name="temporary_close_sorting" value="hide"
                                                data-parent-class="flash-deal" id="flash-deal-temporary-close-remove"
                                                class="form-check-input radio--input"
                                                {{ isset($flashDealPriority?->temporary_close_sorting) ? ($flashDealPriority?->temporary_close_sorting == 'hide' ? 'checked' : '') : 'checked' }}>
                                            <label class="mb-0 cursor-pointer" for="flash-deal-temporary-close-remove">
                                                {{ translate('Remove Product From The List If Store Is Temporarily Off') }}
                                            </label>
                                        </div>
                                        <div class="d-flex gap-2 align-items-center">
                                            <input type="radio" name="temporary_close_sorting" value="default"
                                                data-parent-class="flash-deal" id="flash-deal-temporary-close-default"
                                                class="form-check-input radio--input"
                                                {{ isset($flashDealPriority?->temporary_close_sorting) ? ($flashDealPriority?->temporary_close_sorting == 'default' ? 'checked' : '') : 'checked' }}>
                                            <label class="mb-0 cursor-pointer" for="flash-deal-temporary-close-default">
                                                {{ translate('None') }}
                                            </label>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="d-flex justify-content-end mt-4">
                            <button type="submit" class="btn btn-primary px-5">{{ translate('Save') }}</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

@endsection
@push('script')
    <script>
        $("#clearBtn").on("click", function() {
            window.location.href = '{{ url('admin/retail/deal/flash') }}';
        });
    </script>
    <script src="{{ dynamicAsset(path: 'public/assets/back-end/js/admin/deal.js') }}"></script>
@endpush
