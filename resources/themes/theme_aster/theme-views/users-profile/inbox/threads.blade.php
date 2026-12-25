@foreach($allChattingUsers as $chatting)
    <div
        class="chat-list chat-list-item {{ $isFirstThreadPage && $loop->first ? 'active' : '' }} get-ajax-message-view media gap-2 align-items-center"
        data-user-id="{{ $chatting->counterparty_id }}">
        <div class="avatar rounded-circle ">
            @if($chatting->delivery_man_id)
                <img alt=""
                     class="img-fit aspect-1 rounded-circle dark-support"
                     loading="lazy"
                     src="{{ getStorageImages(path: $chatting?->deliveryMan->image_full_url, type: 'avatar') }}">
            @elseif($chatting?->seller_id)
                <img alt=""
                     class="img-fit aspect-1 rounded-circle dark-support"
                     loading="lazy"
                     src="{{ getStorageImages(path: $chatting?->seller?->shop->image_full_url, type: 'shop') }}">
            @else
                <img alt=""
                     class="img-fit aspect-1 rounded-circle dark-support"
                     loading="lazy"
                     src="{{ getStorageImages(path: getInHouseShopConfig(key:'image_full_url'), type: 'shop') }}">
            @endif
        </div>
        <div class="media-body">
            <div class="chat-people-name gap-2 align-items-center mb-1">
                <div
                    class="text-truncate d-flex align-items-center gap-1 width--100">
                    <h6 class="fs-12 seller {{ $isFirstThreadPage && $loop->first ? '' : 'fw-normal' }}">{{ $chatting->counterparty_name }}</h6>
                    @include('theme-views.partials._verified-badge', ['isVerified' => $chatting->is_counterparty_verified])
                    <div class="fs-12 text-muted"></div>
                </div>

                <div class="fs-9">
                    {{$chatting->created_at->diffForHumans()}}
                </div>
            </div>
            <p class="fs-10 d-flex align-items-center justify-content-between">
                @if($chatting->message)
                    <span class="line-clamp-1">{{ $chatting->message }}</span>
                @elseif(json_decode($chatting['attachment'], true) !=null)
                    <span>
                    <i class="bi bi-paperclip"></i>
                    {{ translate('Sent attachments') }}
                </span>
                @endif
                @if($chatting['unseen_message_count'] > 0)
                    <span class="chatting-count-badge"
                          id="count-unread-messages-{{ $chatting->counterparty_id }}">{{ $chatting['unseen_message_count'] }}</span>
                @endif
            </p>
        </div>
    </div>
@endforeach
