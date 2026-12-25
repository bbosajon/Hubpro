@foreach($allChattingUsers as $chatting)
    <div
        class="list_filter chat_list {{ $isFirstThreadPage && $loop->first ? 'active' : '' }} get-ajax-message-view"
        data-user-id="{{ $chatting->counterparty_id }}">
        <div class="chat_people">
            <div class="chat_img">
                @if($chatting->delivery_man_id)
                    <img loading="lazy" decoding="async" alt="" class="__inline-14 __rounded-10 img-profile"
                         src="{{ getStorageImages(path: $chatting?->deliveryMan->image_full_url, type: 'avatar') }}">
                @elseif($chatting?->seller_id)
                    <img loading="lazy" decoding="async" alt="" class="__inline-14 __rounded-10 img-profile"
                         src="{{ getStorageImages(path: $chatting?->seller?->shop->image_full_url, type: 'shop') }}">
                @else
                    <img loading="lazy" decoding="async" alt="" class="__inline-14 __rounded-10 img-profile"
                         src="{{ getStorageImages(path: getInHouseShopConfig(key:'image_full_url'), type: 'shop') }}">
                @endif
            </div>
            <div class="chat_ib">
                <div>
                    <div
                        class="d-flex flex-wrap align-items-center justify-content-between mb-1">
                        <h5 class="{{$chatting->unseen_message_count > 0 ? 'active-text' : ''}}">
                            {{ $chatting->counterparty_name }}
                            @include('web-views.partials._verified-badge', ['isVerified' => $chatting->is_counterparty_verified])
                        </h5>
                        <span class="date">
                        {{$chatting->created_at->diffForHumans()}}
                    </span>
                    </div>

                    <div
                        class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                        @if($chatting->message)
                            <span
                                class="last-msg">{{ $chatting->message }}</span>
                        @elseif(json_decode($chatting['attachment'], true) !=null)
                            <span class="last-msg">
                                <i class="fa fa-paperclip pe-1"></i>
                                {{ translate('Sent attachments') }}
                            </span>
                        @endif
                        @if($chatting->unseen_message_count > 0)
                            <span id="count-unread-messages-{{ $chatting->counterparty_id }}"
                                  class="new-msg badge btn--primary rounded-full">
                                {{ $chatting->unseen_message_count }}
                            </span>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
@endforeach
