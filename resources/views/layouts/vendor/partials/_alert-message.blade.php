<div class="alert--container active">
    <a href="{{ is_null(auth('seller')->id())
        ? route('admin.people.messages.index', ['type' => 'customer'])
        : route('vendor.messages.index') }}">
        <div class="alert alert--message-2 alert-dismissible fade show "  id="chatting-new-notification-check" role="alert">
            <img width="28" src="{{ dynamicAsset(path: 'public/assets/back-end/img/icons/chatting-notification.svg') }}" alt="">
            <div class="w-0">
                <h6>{{ translate('Message') }}</h6>
                <span id="chatting-new-notification-check-message">
                    {{ translate('New Message') }}
                </span>
            </div>
            <button type="button" class="close position-relative p-0" data-dismiss="alert" aria-label="Close">
                <span aria-hidden="true">&times;</span>
            </button>
        </div>
    </a>

    @if(config('app.mode') == 'demo')
        <div class="alert alert--message-2 alert-dismissible fade show" id="demo-reset-warning">
            <img width="28" class="align-self-start" src="{{ dynamicAsset(path: 'public/assets/back-end/img/info-2.png') }}" alt="">
            <div class="w-0">
                <h6>{{ translate('Warning').'!'}}</h6>
                <span class="warning-message">
                    {{ translate('Though it is a demo site').'. '.translate('You were logged out. The session resets every hour.') }}
                </span>
            </div>
            <button type="button" class="close position-relative p-0 demo-reset-warning-close" aria-label="Close">
                <span aria-hidden="true">&times;</span>
            </button>
        </div>
        <script src="{{ dynamicAsset(path: 'public/assets/backend/libs/demo-reset-warning/demo-reset-warning.js') }}"></script>
    @endif

    <div class="alert alert--message-2 alert-dismissible fade show product-limited-stock-alert">
        <div class="d-flex aspect-1 overflow-hidden">
            <img width="28" class="align-self-start image aspect-1" src="" alt="">
        </div>
        <div class="w-0 text-start">
            <span class="badge badge-soft-info fs-12 mb-1 d-none module-label"></span>
            <h6 class="title text-truncate text-wrap line-2"></h6>
            <span class="message">
            </span>
            <div class="d-flex justify-content-between gap-3 mt-2">
                <a href="javascript:" class="text-decoration-underline text-capitalize product-stock-alert-hide">{{translate('Do not show again')}}</a>
                <a href="javascript:" class="text-decoration-underline text-capitalize product-list">{{translate('Click to view')}}</a>
            </div>
        </div>
        <button type="button" class="close position-relative p-0 product-stock-limit-close">
            <span aria-hidden="true">&times;</span>
        </button>
    </div>


    <div class="alert alert--message-2 alert-dismissible fade show product-restock-stock-alert">
        <div class="d-flex">
            <img width="28" class="align-self-start aspect-1 border rounded image d-none" alt="">
        </div>
        <div class="w-0 text-start">
            <h6 class="title text-truncate text-wrap line-2"></h6>
            <span class="message">
            </span>
            <div class="d-flex justify-content-between gap-3 mt-2">
                <a href="javascript:" class="text-decoration-underline text-capitalize product-restock-request-alert-hide">{{translate('Do not show again')}}</a>
                <a href="javascript:" class="text-decoration-underline text-capitalize get-view-by-onclick product-link"
                   data-link="">
                    {{translate('Click to view')}}
                </a>
            </div>
        </div>
        <button type="button" class="close position-relative p-0 product-restock-stock-close">
            <span aria-hidden="true">&times;</span>
        </button>
    </div>


    <div class="alert alert--message-3 alert--message-for-pos border-bottom alert-dismissible fade show">
        <img width="28" src="{{ dynamicAsset(path: 'public/assets/back-end/img/warning.png') }}" alt="">
        <div class="w-0">
            <h6 class="title text-truncate text-wrap line-2">{{ translate('Warning').'!'}}</h6>
            <span class="warning-message"></span>
        </div>
        <button type="button" class="close position-relative p-0 close-alert--message-for-pos">
            <span aria-hidden="true">&times;</span>
        </button>
    </div>
</div>

