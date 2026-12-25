@php
    use App\Enums\GlobalConstant;
@endphp
@if (isset($chattingMessages))
    @foreach($chattingMessages as $key => $message)
            <?php
            $documentExtensions = GlobalConstant::DOCUMENT_EXTENSION;
            $documentFiles = [];
            $otherFiles = [];
            if (!empty($message->attachment_full_url)) {
                foreach ($message->attachment_full_url as $attachment) {
                    $extension = strrchr($attachment['key'], '.');
                    if (in_array($extension, $documentExtensions)) {
                        $documentFiles[] = $attachment;
                    } else {
                        $otherFiles[] = $attachment;
                    }
                }
            }
            ?>
        @if ($message->sent_by_seller || $message->sent_by_admin || $message->sent_by_delivery_man)
            <div class="incoming_msg d-flex align-items-end">
                <div class="incoming_msg_img">
                    <img
                        src="{{ $userType == 'admin' ? getStorageImages(path: getInHouseShopConfig(key: 'image_full_url'), type: 'shop') : ( $userType == 'vendor' ? getStorageImages(path: $message?->shop?->image_full_url, type: 'shop') : getStorageImages(path: $message?->deliveryMan?->image_full_url, type: 'avatar')) }}"
                        alt="Image Description">
                </div>
                <div class="received_msg d-flex flex-column align-items-start">
                    <div class="received_withdraw_msg d-flex flex-column align-items-start gap-2"
                         data-toggle="tooltip"
                         @if($message->created_at->diffInDays() > 6)
                             title="{{ $message->created_at->format('M-d-Y h:i A') }}"
                         @elseif($message->created_at->isYesterday())
                             title="Yesterday {{ $message->created_at->format('h:i A') }}"
                         @elseif($message->created_at->isToday())
                             title="Today {{ $message->created_at->format('h:i A') }}"
                         @else
                             title="{{ $message->created_at->format('l h:i A') }}"
                        @endif
                    >
                        @if (count($message->attachment_full_url) >0)
                            @if(count($documentFiles) > 0)
                                <div class="d-flex flex-wrap">
                                    <div
                                        class="d-flex gap-2 justify-content-start align-items-center position-relative">
                                        <div class="row g-1 flex-wrap pt-1 justify-content-start gap-2">
                                            @foreach ($documentFiles as $secondIndex => $attachment)
                                                @php($extension = strrchr($attachment['key'],'.'))
                                                @php($icon = in_array($extension,['.pdf','.doc','docx','.txt']) ? 'word-icon': 'default-icon')
                                                @php($downloadPath = $attachment['path'])
                                                <div class="d-flex">
                                                    <a class="text--title" href="{{$downloadPath}}" target="_blank">
                                                        <div class="uploaded-file-item">
                                                            <div
                                                                class="d-flex align-items-center justify-content-between gap-2">
                                                                <div class="d-flex gap-2 align-items-center">
                                                                    <img
                                                                        src="{{theme_asset('public/assets/front-end/img/'.$icon.'.png')}}"
                                                                        class="file-icon" alt="">
                                                                    <div class="upload-file-item-content">
                                                                        <div class="pdf-file-name">
                                                                            {{($attachment['key'])}}
                                                                        </div>
                                                                        <small>{{ $attachment['size_label'] ?? '' }}</small>
                                                                    </div>
                                                                </div>
                                                                <a
                                                                    class="btn btn--download d-flex justify-content-center align-items-center"
                                                                    href="{{ $attachment['path'] ?? '' }}"
                                                                    download>
                                                                    <i class="tio-download-to"></i>
                                                                </a>
                                                            </div>
                                                        </div>
                                                    </a>
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                </div>
                            @endif
                            @if(count($otherFiles) > 0)
                                <div class="d-flex justify-content-end align-items-center flex-wrap">
                                    <div
                                        class="zip-wrapper d-flex justify-content-start align-items-center position-relative gap-3">
                                            <?php
                                            $isSingleDownload = count($otherFiles) === 1;
                                            $singleFilePath = $isSingleDownload ? $otherFiles[0]['path'] : '';
                                            ?>
                                        <div
                                            class="row g-1 gap-2 flex-wrap justify-content-start align-items-center max-w-150px zip-images">
                                            @foreach ($otherFiles as $secondIndex => $attachment)
                                                @php($extension = strrchr($attachment['key'],'.'))
                                                @php($downloadPath = $attachment['path'])
                                                <div
                                                    class="position-relative align-items-center img_row{{$secondIndex}} {{$secondIndex > 3 ? 'd-none' : 'd-flex'}}">
                                                        <a data-toggle="modal"
                                                           data-target="#imgViewModal"
                                                           data-path="{{ in_array($extension, GlobalConstant::VIDEO_EXTENSION) ? ($attachment['path'] ?? '') : getStorageImages(path: $attachment, type: 'backend-basic') }}"
                                                           data-type="video"
                                                           href="javascript:"
                                                           download
                                                           class="position-relative {{ in_array($extension, GlobalConstant::VIDEO_EXTENSION) ? '' : 'aspect-1 overflow-hidden d-block border rounded' }}"
                                                           data-index="{{ $secondIndex }}">
                                                            @if(in_array($extension, GlobalConstant::VIDEO_EXTENSION))
                                                                <video class="rounded video-element" width="100"
                                                                       height="60" preload="metadata">
                                                                    <source src="{{ $attachment['path'] ?? '' }}"
                                                                            type="video/mp4">
                                                                    <source src="{{ $attachment['path'] ?? '' }}"
                                                                            type="video/ogg">
                                                                    Your browser does not support the video tag.
                                                                </video>
                                                                <button type="button"
                                                                        class="btn video-play-btn text-primary rounded-circle bg-white p-1 d-flex justify-content-center align-items-center">
                                                                    <i class="tio-play"></i>
                                                                </button>
                                                            @else
                                                                <img class="img-fit aspect-1 w-60px" alt=""
                                                                     src="{{ getStorageImages(path: $attachment, type: 'backend-basic') }}">
                                                            @endif
                                                                @if($secondIndex == 3 && count($otherFiles) > 4 )
                                                                    <div class="extra-images">
                                                            <span class="extra-image-count">
                                                                +{{ count($otherFiles) - 3 }}
                                                            </span>
                                                                    </div>
                                                                @endif
                                                        </a>
                                                </div>
                                            @endforeach
                                        </div>
                                        <a download
                                           href="{{ $isSingleDownload && $singleFilePath ? $singleFilePath : 'javascript:' }}"
                                           class="btn btn--download d-flex justify-content-center align-items-center flex-shrink-0 {{ count($otherFiles) > 1 ? 'zip-download' : '' }}">
                                            <i class="tio-download-to"></i>
                                        </a>
                                    </div>
                                </div>
                            @endif
                        @endif
                        @if($message->message)
                            <div class="d-inline-block">
                                <p>
                                    {{$message->message}}
                                </p>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        @else
            <div class="outgoing_msg">
                <div class="send_msg d-flex flex-column align-items-end gap-2" data-toggle="tooltip"
                     @if($message->created_at->diffInDays() > 6)
                         title="{{ $message->created_at->format('M-d-Y h:i A') }}"
                     @elseif($message->created_at->isYesterday())
                         title="Yesterday {{ $message->created_at->format('h:i A') }}"
                     @elseif($message->created_at->isToday())
                         title="Today {{ $message->created_at->format('h:i A') }}"
                     @else
                         title="{{ $message->created_at->format('l h:i A') }}"
                    @endif
                >
                    @if (count($message->attachment_full_url) >0)
                        @if(count($documentFiles) > 0)
                            <div class="d-flex justify-content-end flex-wrap">
                                <div
                                    class="d-flex gap-2 justify-content-end align-items-center position-relative">
                                    <div class="row g-1 flex-wrap pt-1 justify-content-end gap-2">
                                        @foreach ($documentFiles as $secondIndex => $attachment)
                                            @php($icon = in_array($extension,['.pdf','.doc','docx','.txt']) ? 'word-icon': 'default-icon')
                                            @php($downloadPath = $attachment['path'])
                                            <div class="d-flex">
                                                <a class="text--title" href="{{$downloadPath}}" target="_blank">
                                                    <div class="uploaded-file-item">
                                                        <div
                                                            class="d-flex align-items-center justify-content-between gap-2">
                                                            <div class="d-flex gap-2 align-items-center">
                                                                <img
                                                                    src="{{theme_asset('public/assets/front-end/img/'.$icon.'.png')}}"
                                                                    class="file-icon" alt="">
                                                                <div class="upload-file-item-content">
                                                                    <div class="pdf-file-name">
                                                                        {{($attachment['key'])}}
                                                                    </div>
                                                                    <small>{{ $attachment['size_label'] ?? '' }}</small>
                                                                </div>
                                                            </div>
                                                            <a
                                                                class="btn btn--download d-flex justify-content-center align-items-center"
                                                                href="{{ $attachment['path'] ?? '' }}"
                                                                download>
                                                                <i class="tio-download-to"></i>
                                                            </a>
                                                        </div>
                                                    </div>
                                                </a>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                        @endif
                        @if(count($otherFiles) > 0)
                            <div class="d-flex justify-content-end flex-wrap">
                                <div
                                    class="zip-wrapper d-flex gap-3 justify-content-end align-items-center position-relative">
                                        <?php
                                        $isSingleDownload = count($otherFiles) === 1;
                                        $singleFilePath = $isSingleDownload ? $otherFiles[0]['path'] : '';
                                        ?>

                                    <a download
                                       href="{{ $isSingleDownload && $singleFilePath ? $singleFilePath : 'javascript:' }}"
                                       class="btn btn--download d-flex justify-content-center align-items-center flex-shrink-0 {{ count($otherFiles) > 1 ? 'zip-download' : '' }}">
                                       <i class="tio-download-to"></i>
                                    </a>
                                    <div class="row g-1 gap-2 flex-wrap pt-1 justify-content-end  max-w-150px zip-images">
                                        @foreach ($otherFiles as $secondIndex => $attachment)
                                            @php($extension = strrchr($attachment['key'],'.'))
                                            <div
                                                class="position-relative img_row{{$secondIndex}} {{$secondIndex > 3 ? 'd-none' : 'd-flex'}}">
                                                <a data-toggle="modal"
                                                   data-target="#imgViewModal"
                                                   data-path="{{ in_array($extension, GlobalConstant::VIDEO_EXTENSION) ? ($attachment['path'] ?? '') : getStorageImages(path: $attachment, type: 'backend-basic') }}"
                                                   data-type="{{ in_array($extension, GlobalConstant::VIDEO_EXTENSION) ? 'video' : 'image' }}"
                                                   href="javascript:"
                                                   download
                                                   class="position-relative {{ in_array($extension, GlobalConstant::VIDEO_EXTENSION) ? '' : 'aspect-1 overflow-hidden d-block border rounded' }}"
                                                   data-index="{{ $secondIndex }}">
                                                    @if(in_array($extension, GlobalConstant::VIDEO_EXTENSION))
                                                        <video class="rounded video-element" width="100"
                                                               height="60"
                                                               preload="metadata">
                                                            <source src="{{ $attachment['path'] ?? '' }}"
                                                                    type="video/mp4">
                                                            <source src="{{ $attachment['path'] ?? '' }}"
                                                                    type="video/ogg">
                                                            Your browser does not support the video tag.
                                                        </video>
                                                        <button type="button"
                                                                class="btn video-play-btn text-primary rounded-circle bg-white p-1 d-flex justify-content-center align-items-center">
                                                            <i class="tio-play"></i>
                                                        </button>
                                                    @else
                                                        <img class="img-fit aspect-1 w-60px" alt=""
                                                             src="{{ getStorageImages(path: $attachment, type: 'backend-basic') }}">
                                                    @endif

                                                    @if($secondIndex == 3 && count($otherFiles) > 4 )
                                                        <div class="extra-images">
                                                                            <span class="extra-image-count">
                                                                                +{{ count($otherFiles) - 3 }}
                                                                            </span>
                                                        </div>
                                                    @endif
                                                </a>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                        @endif
                    @endif
                    @if($message->message)
                        <div class="d-inline-block">
                            <p class="btn--primary">
                                {{$message->message}}
                            </p>
                        </div>
                    @endif
                </div>
            </div>
        @endif
    @endForeach
    <div id="down"></div>
@endif

@push('script')
    <script src="{{ theme_asset(path: 'public/assets/front-end/js/js-zip/jszip.min.js')}}" defer></script>
    <script src="{{ theme_asset(path: 'public/assets/front-end/js/js-zip/FileSaver.min.js')}}" defer></script>
@endpush
