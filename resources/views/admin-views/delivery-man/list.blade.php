@extends('layouts.admin.app')
@include('layouts.admin.partials.assets._spartan-image-picker')

@section('title',translate('Deliveryman List'))

@section('content')
    <div class="content container-fluid">
        <div class="mb-3">
            <h2 class="h1 mb-0 text-capitalize d-flex align-items-center gap-2">
                <img src="{{dynamicAsset(path: 'public/assets/back-end/img/deliveryman.png')}}" width="20" alt="">
                {{translate('Delivery Man')}} <span class="badge badge-soft-dark radius-50 fs-12">{{ $deliveryMens->total() }}</span>
            </h2>
        </div>

        <div class="card">
            <div class="card-body">
                <div class="d-flex justify-content-between gap-3 flex-wrap align-items-center mb-4">
                    <div class="flex-grow-1 max-w-300 min-w-100-mobile">
                        <form action="{{url()->current()}}" method="GET">
                            <div class="input-group">
                                <input id="datatableSearch_" type="search" name="searchValue" class="form-control"
                                       placeholder="{{translate('Search by name').','.translate('Contact information')}}" aria-label="Search" value="{{ request('searchValue') }}" >
                                <div class="input-group-append search-submit">
                                    <button type="submit">
                                        <i class="fi fi-rr-search"></i>
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>

                    <div class="d-flex flex-wrap justify-content-start justify-content-md-end align-items-center gap-3 min-w-100-mobile">
                        <a type="button" class="btn btn-outline-primary" href="{{ route('admin.people.delivery-man.export', ['searchValue' => request('searchValue'), 'sort_by' => request('sort_by')]) }}">
                            <i class="fi fi-sr-inbox-in"></i>
                            <span class="fs-12">{{ translate('Export') }}</span>
                        </a>

                        <div class="d-flex flex-wrap gap-3 align-items-center justify-content-sm-end flex-grow-1">
                            <div class="dropdown">
                                <div class="position-relative">
                                    @if(!empty(request('sort_by')))
                                        <div class="position-absolute inset-inline-end-0 top-0 mt-n1 me-n1 btn-circle bg-danger border border-white border-2" style="--size: 14px;"></div>
                                    @endif
                                </div>
                                <button type="button" class="btn {{ !empty(request('sort_by')) ? 'btn-primary' : 'btn-outline-primary' }}" data-bs-toggle="dropdown">
                                    <i class="fi fi-sr-sort-alt"></i>
                                    <span class="fs-12">{{ translate('Sorting') }}</span>
                                    <i class="fi fi-rr-angle-small-down"></i>
                                </button>
                                <ul class="dropdown-menu dropdown-menu-right">
                                    <li>
                                        <a class="dropdown-item d-flex align-items-center gap-2"
                                           href="{{ route('admin.people.delivery-man.list', ['sort_by' => 'latest', 'searchValue' => request('searchValue')]) }}">
                                            @if(empty(request('sort_by')) || request('sort_by') == 'latest')
                                                <span class="text-success pt-1">
                                                <i class="fi fi-sr-check-circle"></i>
                                            </span>
                                            @elseif(!empty(request('sort_by')) && request('sort_by') != 'latest')
                                                <span class="text-dark pt-1">
                                                <i class="fi fi-sr-circle"></i>
                                            </span>
                                            @endif
                                            {{ translate('Default') }} ({{ translate('Recent Created') }})
                                        </a>
                                    </li>

                                    <li>
                                        <a class="dropdown-item d-flex align-items-center gap-2"
                                           href="{{ route('admin.people.delivery-man.list', ['sort_by' => 'oldest', 'searchValue' => request('searchValue')]) }}">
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
                                    </li>

                                    <li>
                                        <a class="dropdown-item d-flex align-items-center gap-2"
                                           href="{{ route('admin.people.delivery-man.list',['sort_by' => 'rating', 'searchValue' => request('searchValue')]) }}">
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
                                    </li>
                                </ul>
                            </div>
                        </div>

                        <a href="{{route('admin.people.delivery-man.add')}}" class="btn btn-primary text-nowrap">
                            <i class="fi fi-rr-plus-small"></i>
                            {{ translate('Add Delivery Man') }}
                        </a>
                    </div>
                </div>

                <div class="table-responsive datatable-custom">
                    <table class="table table-hover table-borderless table-thead-bordered align-middle card-table">
                        <thead class="thead-light thead-50 text-capitalize table-nowrap">
                            <tr>
                                <th>{{translate('Serial')}}</th>
                                <th>{{translate('Name')}}</th>
                                <th>{{translate('Contact information')}}</th>
                                <th>{{translate('Total Orders')}}</th>
                                <th>{{translate('Rating')}}</th>
                                <th class="text-center">{{translate('Status')}}</th>
                                <th class="text-center">{{translate('Action')}}</th>
                            </tr>
                        </thead>

                        <tbody id="set-rows">
                        @foreach($deliveryMens as $key => $deliveryMen)
                            <tr>
                                <td>{{$deliveryMens->firstitem()+$key}}</td>
                                <td>
                                    <div class="d-flex align-items-center gap-10">
                                        <img class="avatar rounded-circle object-fit-cover flex-shrink-0" width="50" height="50" alt="" src="{{getStorageImages(path:$deliveryMen->image_full_url,type:'backend-profile')}}">
                                        <a title="{{ $deliveryMen['f_name'].' '.$deliveryMen['l_name'] }}" class="text-dark text-hover-primary text-wrap" href="{{ route('admin.people.delivery-man.earning-statement-overview', ['id' => $deliveryMen['id']]) }}">
                                            {{ $deliveryMen['f_name'].' '.$deliveryMen['l_name'] }}
                                        </a>
                                    </div>
                                </td>
                                <td>
                                    <div class="d-flex flex-column gap-1">
                                        <div><a class="text-dark text-hover-primary" href="mailto:{{$deliveryMen['email']}}"><strong>{{$deliveryMen['email']}}</strong></a></div>
                                        <a class="text-dark text-hover-primary" href="tel:{{$deliveryMen['country_code']}}{{$deliveryMen['phone']}}">
                                            {{ $deliveryMen['country_code'].$deliveryMen['phone'] }}</a>
                                    </div>
                                </td>
                                <td>
                                    <a href="{{ route('admin.retail.orders.list', ['all', 'delivery_man_id' => $deliveryMen['id']]) }}" class="badge badge-info text-bg-info">
                                        <span>{{ $deliveryMen->orders_count }}</span>
                                    </a>
                                </td>
                                <td>
                                    <a href="{{ route('admin.people.delivery-man.rating', ['id' => $deliveryMen['id']]) }}" class="badge badge-info text-bg-info">
                                        <span class="d-inline-flex align-items-center gap-1">{{ isset($deliveryMen->rating[0]->average) ? number_format($deliveryMen->rating[0]->average, 2, '.', ' ') : 0 }}
                                            <i class="fi fi-sr-star"></i>
                                        </span>
                                    </a>
                                </td>
                                <td>
                                    <form action="{{route('admin.people.delivery-man.status-update')}}"
                                          method="post" id="deliveryman_status{{$deliveryMen['id']}}-form"
                                          class="no-reload-form">
                                        @csrf
                                        <input type="hidden" name="id" value="{{$deliveryMen['id']}}">
                                        <label class="switcher mx-auto" for="deliveryman_status{{$deliveryMen['id']}}">
                                            <input
                                                class="switcher_input custom-modal-plugin"
                                                type="checkbox" value="1" name="status"
                                                id="deliveryman_status{{$deliveryMen['id']}}"
                                                {{ $deliveryMen->is_active == 1 ? 'checked':'' }}
                                                data-modal-type="input-change-form"
                                                data-modal-form="#deliveryman_status{{$deliveryMen['id']}}-form"
                                                data-on-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/deliveryman-status-on.png') }}"
                                                data-off-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/deliveryman-status-off.png') }}"
                                                data-on-title = "{{translate('Want to Turn ON :item', ['item' => translate('Deliveryman Status')]).'?'}}"
                                                data-off-title = "{{translate('Want to Turn OFF :item', ['item' => translate('Deliveryman Status')]).'?'}}"
                                                data-on-message = "<p>{{translate('This delivery man can log in and deliver products.')}}</p>"
                                                data-off-message = "<p>{{translate('This delivery man cannot log in or deliver products.')}}</p>"
                                                data-on-button-text="{{ translate('Turn On') }}"
                                                data-off-button-text="{{ translate('Turn Off') }}">
                                            <span class="switcher_control"></span>
                                        </label>
                                    </form>
                                </td>
                                <td>
                                    <div class="d-flex justify-content-center align-items-center gap-10">
                                        <a  class="btn btn-outline-primary icon-btn edit" title="{{translate('Edit')}}" href="{{route('admin.people.delivery-man.edit',[$deliveryMen['id']])}}">
                                            <i class="fi fi-rr-pencil"></i>
                                        </a>
                                        <a title="Earning Statement" class="btn btn-outline-info icon-btn" href="{{ route('admin.people.delivery-man.earning-statement-overview', ['id' => $deliveryMen['id']]) }}">
                                            <i class="fi fi-rr-sack-dollar"></i>
                                        </a>
                                        <a class="btn btn-outline-danger icon-btn delete delete-data" href="javascript:" data-id="delivery-man-{{$deliveryMen['id']}}" title="{{ translate('Delete')}}">
                                            <i class="fi fi-rr-trash"></i>
                                        </a>
                                    </div>
                                    <form action="{{route('admin.people.delivery-man.delete',[$deliveryMen['id']])}}"
                                            method="post" id="delivery-man-{{$deliveryMen['id']}}">
                                        @csrf @method('delete')
                                    </form>
                                </td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="mt-4">
                    <div class="px-4 d-flex justify-content-center justify-content-md-end">
                        {!! $deliveryMens->links() !!}
                    </div>
                </div>
                @if(count($deliveryMens)==0)
                    @include('layouts.admin.partials._empty-state',['text'=>'no_delivery_man_found'],['image'=>'default'])
                @endif
            </div>
        </div>
    </div>
@endsection

@push('script_2')
    <script src="{{dynamicAsset(path: 'public/assets/back-end/js/admin/deliveryman.js')}}"></script>
@endpush
