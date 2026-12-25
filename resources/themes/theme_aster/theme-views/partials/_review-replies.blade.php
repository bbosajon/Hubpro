@foreach($replies as $reviewReply)
    <div class="{{ $wrapperClass ?? 'ps-4 mt-3 pb-4' }}" data-review-reply="{{ $reviewReply->replied_by }}">
        <div class="review-reply rounded bg-E9F3FF80 p-3 mx-4 {{ $replyClass ?? '' }}">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
                <div class="d-flex align-items-center gap-2">
                    <img loading="lazy" decoding="async" src="{{ dynamicAsset('public/assets/front-end/img/seller-reply-icon.png') }}" alt="">
                    <h6 class="font-bold fs-14 m-0">{{ $reviewReply->isFromAdmin() ? translate('Reply from admin') : translate('Reply from seller') }}</h6>
                </div>
                <span class="opacity-50 fs-12">{{ $reviewReply->created_at?->format('M-d-Y') }}</span>
            </div>
            <p class="fs-14">{!! nl2br(e(strip_tags($reviewReply->reply_text ?? ''))) !!}</p>
        </div>
    </div>
@endforeach
