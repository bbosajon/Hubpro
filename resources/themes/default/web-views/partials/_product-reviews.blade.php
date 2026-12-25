@foreach($productReviews as $productReview)
    <div class="">
        <div class="row product-review d-flex mb-3">
            <div class="col-md-4 d-flex mb-3">
                <div class="media media-ie-fix me-4 {{ $productReview->replies->isNotEmpty() ? 'before-content-border' : '' }}">
                    <img loading="lazy" decoding="async" class="rounded-circle __img-64 object-cover"
                         src="{{ isset($productReview->user) ? getStorageImages(path: $productReview->user->image_full_url, type: 'avatar') : theme_asset(path: 'public/assets/front-end/img/image-place-holder.png') }}"
                         alt="{{isset($productReview->user)?$productReview->user->f_name : translate('Not exist')}}"/>
                    <div
                        class="media-body {{Session::get('direction') === "rtl" ? 'pr-3' : 'pl-3'}} text-body">
                        <span class="mb-0 text-body font-semi-bold fs-13">{{isset($productReview->user)?$productReview->user->f_name.' '.$productReview->user->l_name : translate('Not exist')}}</span>
                        @include('web-views.partials._rating-display', [
                            'rating' => $productReview->rating ?? 0,
                            'count' => 0,
                            'size' => 'sm',
                            'showEmpty' => true,
                        ])
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <?php
                    $comment = $productReview?->comment ?? '';
                ?>
                <p class="text-body __text-sm text-break m-0">
                    {{ \Illuminate\Support\Str::limit($comment, 180) }}

                    @if(strlen($comment) > 180)
                        <a href="javascript:void(0)"
                           class="text-primary ms-1"
                           data-toggle="modal"
                           data-target="#reviewCommentModal{{ $productReview->id }}">
                            {{ translate('Read more') }}
                        </a>
                    @endif
                </p>

                @if(strlen($comment) > 180)
                    <div class="modal fade" id="reviewCommentModal{{ $productReview->id }}" tabindex="-1">
                        <div class="modal-dialog modal-dialog-centered modal-lg">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title mb-0 fs-16">{{ translate('Review Comment') }}</h5>
                                    <button type="button" class="close"
                                            data-dismiss="modal" aria-label="Close">
                                        <span aria-hidden="true">&times;</span>
                                    </button>
                                </div>
                                <div class="modal-body">
                                    <p class="mb-0 fs-14">{{ $comment }}</p>
                                </div>
                            </div>
                        </div>
                    </div>
                @endif

                <div class="d-flex flex-wrap gap-2 mt-3">
                    @if (!empty($productReview->attachment_full_url))
                        @foreach ($productReview->attachment_full_url as $key => $attachment)
                            <img loading="lazy" decoding="async" data-link="{{ getStorageImages(path: $attachment, type: 'product')}}"
                                 class="cz-image-zoom __img-70 rounded border show-instant-image"
                                 src="{{ getStorageImages(path: $attachment, type: 'product') }}"
                                 alt="{{ translate('Product') }}">
                        @endforeach
                    @endif
                </div>
            </div>
            <div class="col-md-2 text-body">
                <span class="float-end font-semi-bold fs-13">{{isset($productReview->updated_at) ? $productReview->updated_at->format('M-d-Y') : ''}}</span>
            </div>
        </div>
    </div>

    @include('web-views.partials._review-replies', ['replies' => $productReview->replies])
@endforeach
