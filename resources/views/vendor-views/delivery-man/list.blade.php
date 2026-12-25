@extends('layouts.vendor.app')
@include('layouts.vendor.partials.libs._spartan-multi-image-picker')
@section('title',translate('Deliveryman List'))
@push('css_or_js')
    <meta name="csrf-token" content="{{ csrf_token() }}">
@endpush

@section('content')
    <div class="content container-fluid">
        <div class="mb-3">
            <h2 class="h1 mb-0 text-capitalize d-flex align-items-center gap-2">
                <img width="20" src="{{dynamicAsset(path: 'public/assets/back-end/img/deliveryman.png')}}" alt="">
                {{translate('Deliveryman List')}}
                <span class="badge badge-soft-dark radius-50 fz-14">{{ $deliveryMen->total() }}</span>
            </h2>
        </div>
        <div class="card">
            <div class="px-3 py-4">
                <div class="d-flex justify-content-between gap-3 flex-wrap align-items-center">
                    <div class="flex-grow-1 max-w-300 min-w-100-mobile">
                        <form action="{{url()->current()}}" method="GET">
                            <div class="input-group">
                                <input id="datatableSearch_" type="search" name="search" class="form-control"
                                       placeholder="{{translate('Search by name').','.translate('Contact information')}}"
                                       aria-label="Search" value="{{ request('search') }}">
                                <div class="input-group-append search-submit">
                                    <button type="submit">
                                        <i class="fi fi-rr-search"></i>
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>

                    <div class="d-flex flex-wrap justify-content-start justify-content-md-end align-items-center gap-2 min-w-100-mobile">
                        <div class="dropdown">
                            <a type="button" class="btn btn-outline--primary text-nowrap"
                               href="{{route('vendor.delivery-man.export',['search' => request('search'), 'sort_by' => request('sort_by')])}}">
                                <img width="14" src="{{dynamicAsset(path: 'public/assets/back-end/img/excel.png')}}"
                                     class="excel" alt="">
                                <span class="ps-2">{{ translate('Export') }}</span>
                            </a>
                        </div>
                        <div class="dropdown">
                            <div class="position-relative">
                                @if(!empty(request('sort_by')))
                                    <div class="position-absolute inset-inline-end-0 top-0 mt-n1 me-n1 btn-circle bg-danger border border-white border-2 z-2" style="--size: 12px;"></div>
                                @endif
                            </div>
                            <button class="btn {{ !empty(request('sort_by')) ? 'btn--primary' : 'btn-outline--primary' }} h-100"
                                    type="button"
                                    id="exportDropdown"
                                    data-toggle="dropdown"
                                    aria-haspopup="true"
                                    aria-expanded="false">
                                <i class="fi fi-sr-sort-alt lh-1"></i>
                                <span class="fs-12">{{ translate('Sorting') }}</span>
                                <i class="fi fi-rr-angle-small-down"></i>
                            </button>

                            <div class="dropdown-menu dropdown-menu-right rounded mt-1 py-2 w-100 min-w-200"
                                 aria-labelledby="exportDropdown">

                                <a class="dropdown-item d-flex align-items-center gap-2 px-3 py-2"
                                   href="{{ route('vendor.delivery-man.list', ['sort_by' => 'latest', 'searchValue' => request('searchValue')]) }}">
                                    @if(empty(request('sort_by')) || request('sort_by') == 'latest')
                                        <span class="text-success pt-1">
                                        <i class="fi fi-sr-check-circle"></i>
                                    </span>
                                    @else
                                        <span class="text-dark pt-1">
                                                <i class="fi fi-sr-circle"></i>
                                            </span>
                                    @endif
                                    {{ translate('Default') }} ({{ translate('Recent Created') }})
                                </a>

                                <a class="dropdown-item d-flex align-items-center gap-2 px-3 py-2"
                                   href="{{ route('vendor.delivery-man.list', ['sort_by' => 'oldest', 'searchValue' => request('searchValue')]) }}">
                                    @if(!empty(request('sort_by')) && request('sort_by') == 'oldest')
                                        <span class="text-success pt-1">
                                        <i class="fi fi-sr-check-circle"></i>
                                    </span>
                                    @else
                                        <span class="text-dark pt-1">
                                            <i class="fi fi-sr-circle"></i>
                                        </span>
                                    @endif
                                        {{ translate('Show Older First') }}
                                    </a>

                                <a class="dropdown-item d-flex align-items-center gap-2 px-3 py-2"
                                   href="{{ route('vendor.delivery-man.list',['sort_by' => 'rating', 'searchValue' => request('searchValue')]) }}">
                                    @if(!empty(request('sort_by')) && request('sort_by') == 'rating')
                                        <span class="text-success pt-1">
                                        <i class="fi fi-sr-check-circle"></i>
                                    </span>
                                    @else
                                        <span class="text-dark pt-1">
                                        <i class="fi fi-sr-circle"></i>
                                    </span>
                                    @endif
                                    {{ translate('Top Delivery Man') }}
                                </a>
                            </div>

                        </div>
                        <a href="{{route('vendor.delivery-man.index')}}" class="btn btn--primary text-nowrap">
                            <i class="tio-add"></i>
                            {{translate('Add Delivery Man')}}
                        </a>
                    </div>
                </div>
            </div>
            <div class="table-responsive datatable-custom">
                <table class="table table-hover table-borderless table-thead-bordered table-align-middle card-table">
                    <thead class="thead-light thead-50 text-capitalize table-nowrap">
                    <tr>
                        <th>{{translate('Serial')}}</th>
                        <th>{{translate('Name')}}</th>
                        <th>{{translate('Contact information')}}</th>
                        <th>{{translate('Total Orders')}}</th>
                        <th>{{translate('Rating')}}</th>
                        <th>{{translate('Status')}}</th>
                        <th class="text-center">{{translate('Action')}}</th>
                    </tr>
                    </thead>
                    <tbody id="set-rows">
                    @foreach($deliveryMen as $key=>$deliveryMan)
                        <tr>
                            <td>{{$deliveryMen->firstitem()+$key}}</td>
                            <td>
                                <div class="media align-items-center gap-10">
                                    <img class="avatar avatar-lg rounded-circle" alt=""
                                         src="{{getStorageImages($deliveryMan->image_full_url,type:'backend-profile')}}">
                                    <div class="media-body">
                                        <a title="Earning Statement"
                                           class="title-color hover-c1"
                                           href="{{ route('vendor.delivery-man.wallet.index', ['id' => $deliveryMan['id']]) }}">
                                            {{$deliveryMan['f_name'].' '.$deliveryMan['l_name']}}
                                        </a>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <div class="d-flex flex-column gap-1">
                                    <div><a class="title-color hover-c1"
                                            href="mailto:{{$deliveryMan['email']}}"><strong>{{$deliveryMan['email']}}</strong></a>
                                    </div>
                                    <a class="title-color hover-c1"
                                       href="tel:{{$deliveryMan['country_code']}}{{$deliveryMan['phone']}}">
                                        {{$deliveryMan['country_code'].$deliveryMan['phone']}}</a>
                                </div>
                            </td>
                            <td>
                                <a href="{{ route('vendor.retail.orders.list', ['all', 'delivery_man_id' => $deliveryMan['id']]) }}"
                                   class="badge fz-14 badge-soft--primary">
                                    <span>{{ $deliveryMan->orders_count }}</span>
                                </a>
                            </td>
                            <td>
                                <a href="{{ route('vendor.delivery-man.rating', ['id' => $deliveryMan['id']]) }}"
                                   class="badge fz-14 badge-soft-info">
                                    <span>{{ isset($deliveryMan->rating[0]->average) ? number_format($deliveryMan->rating[0]->average, 2, '.', ' ') : 0 }} <i
                                            class="tio-star"></i> </span>
                                </a>
                            </td>
                            <td>

                                <form action="{{route('vendor.delivery-man.update-status',[$deliveryMan['id']])}}"
                                      method="post" id="deliveryman_status{{$deliveryMan['id']}}-form"
                                      class="deliveryman_status_form">
                                    @csrf
                                    <label class="switcher mx-auto">
                                        <input type="checkbox" class="switcher_input toggle-switch-message"
                                               id="deliveryman_status{{$deliveryMan['id']}}" name="status" value="1"
                                               {{ $deliveryMan->is_active == 1 ? 'checked':'' }}
                                               data-modal-id="toggle-status-modal"
                                               data-toggle-id="deliveryman_status{{$deliveryMan['id']}}"
                                               data-on-image="deliveryman-status-on.png"
                                               data-off-image="deliveryman-status-off.png"
                                               data-on-title="{{translate('Want to Turn ON :item', ['item' => translate('Deliveryman Status')]).'?'}}"
                                               data-off-title="{{translate('Want to Turn OFF :item', ['item' => translate('Deliveryman Status')]).'?'}}"
                                               data-on-message="<p>{{translate('This delivery man can log in and deliver products.')}}</p>"
                                               data-off-message="<p>{{translate('This delivery man cannot log in or deliver products.')}}</p>"
                                        >
                                        <span class="switcher_control"></span>
                                    </label>
                                </form>

                            </td>
                            <td>
                                <div class="d-flex justify-content-center gap-2">
                                    <a class="btn btn-outline--primary btn-sm square-btn"
                                       href="{{route('vendor.delivery-man.update',[$deliveryMan['id']])}}"
                                       title="{{translate('Edit')}}">
                                        <i class="tio-edit"></i>
                                    </a>
                                    <a title="Earning Statement"
                                       class="btn btn-outline-info btn-sm square-btn"
                                       href="{{ route('vendor.delivery-man.wallet.index', ['id' => $deliveryMan['id']]) }}">
                                        <i class="tio-money"></i>
                                    </a>
                                    <a class="btn btn-outline-danger btn-sm square-btn delete-data"
                                       data-id="delivery-man-{{$deliveryMan['id']}}"
                                       title="{{translate('Delete')}}"
                                       href="javascript:"
                                    >
                                        <i class="tio-delete"></i>
                                    </a>
                                    <form action="{{route('vendor.delivery-man.delete',[$deliveryMan['id']])}}"
                                          method="post" id="delivery-man-{{$deliveryMan['id']}}">
                                        @csrf @method('delete')
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @if(count($deliveryMen)==0)
                @include('layouts.vendor.partials._empty-state',['text'=>'no_delivery_man_found'],['image'=>'default'])
            @endif
            <div class="mt-4">
                <div class="px-4 d-flex justify-content-center justify-content-md-end">
                    {!! $deliveryMen->links() !!}
                </div>
            </div>
        </div>
    </div>
    <span id="deliveryman-status-message" data-text="{{translate(':item updated successfully', ['item' => translate('Status')])}}"></span>
@endsection

@push('script_2')
    <script src="{{dynamicAsset(path: 'public/assets/back-end/js/vendor/deliveryman.js')}}"></script>
@endpush
