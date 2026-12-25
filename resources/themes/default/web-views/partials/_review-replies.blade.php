@foreach($replies as $reviewReply)
    @php($plainReply = strip_tags($reviewReply->reply_text ?? ''))
    @php($isLongReply = strlen($plainReply) > 180)
    <div class="pl-md-4 mt-3 mb-3" data-review-reply="{{ $reviewReply->replied_by }}">
        <div class="review-reply rounded bg-E9F3FF80 p-3 ml-md-4 {{ $wrapperClass ?? '' }}">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
                <div class="d-flex align-items-center gap-2">
                    <img loading="lazy" decoding="async" src="{{ dynamicAsset('public/assets/front-end/img/seller-reply-icon.png') }}" alt="">
                    <h6 class="font-bold fs-14 m-0">{{ $reviewReply->isFromAdmin() ? translate('Reply from admin') : translate('Reply from seller') }}</h6>
                </div>
                <span class="opacity-50 fs-12">{{ $reviewReply->created_at?->format('M-d-Y') }}</span>
            </div>
            <p class="fs-14">
                {!! nl2br(e(\Illuminate\Support\Str::limit($plainReply, 180))) !!}
                @if($isLongReply)
                    <a href="javascript:void(0)" class="text-primary ms-1" data-toggle="modal" data-target="#reviewReplyModal{{ $reviewReply->id }}">
                        {{ translate('Read more') }}
                    </a>
                @endif
            </p>
        </div>
    </div>

    @if($isLongReply)
        <div class="modal fade" id="reviewReplyModal{{ $reviewReply->id }}" tabindex="-1">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title mb-0 fs-16">
                            {{ $reviewReply->isFromAdmin() ? translate('Reply from admin') : translate('Reply from seller') }}
                        </h5>
                        <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                            <span aria-hidden="true">&times;</span>
                        </button>
                    </div>
                    <div class="modal-body">
                        <p class="mb-0 fs-14">{!! nl2br(e($plainReply)) !!}</p>
                    </div>
                </div>
            </div>
        </div>
    @endif
@endforeach
