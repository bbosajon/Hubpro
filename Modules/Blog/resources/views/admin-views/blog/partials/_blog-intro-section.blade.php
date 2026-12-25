<div class="card mb-3">
    <form action="{{ route('admin.settings.content.blog.intro') }}" method="post" id="blog-intro-form" data-id="blog-intro-form">
        @csrf
        <div class="card-body">
            <h3 class="mb-4">{{ translate('Intro Section') }}</h3>
            <div class="position-relative nav--tab-wrapper">
                <ul class="nav nav-pills nav--tab lang_tab gap-3 mb-4">
                    @foreach($languages as $lang)
                        <li class="nav-item text-capitalize px-0 {{$lang == $defaultLanguage ? 'active':''}}">
                            <a class="nav-link lang-link form-system-language-tab px-2 {{$lang == $defaultLanguage ? 'active':''}}"
                            href="javascript:"
                            id="{{$lang}}-link">{{getLanguageName($lang).'('.strtoupper($lang).')'}}</a>
                        </li>
                    @endforeach
                </ul>
                <div class="nav--tab__prev">
                    <button type="button" class="btn btn-circle border-0 bg-white text-primary">
                        <i class="fi fi-sr-angle-left"></i>
                    </button>
                </div>
                <div class="nav--tab__next">
                    <button type="button" class="btn btn-circle border-0 bg-white text-primary">
                        <i class="fi fi-sr-angle-right"></i>
                    </button>
                </div>
            </div>
            <div class="bg-section p-12 p-sm-20 rpunded-10">
                @foreach($languages as $lang)
                    <div class="{{$lang != $defaultLanguage ? 'd-none':''}} form-system-language-form"
                         id="{{$lang}}-form">
                        <div class="form-group mb-3">
                            <label class="form-label" for="intro-title-{{$lang}}">
                                {{ translate('Title') }}({{strtoupper($lang)}})
                                <span class="input-required-icon">{{ $lang == $defaultLanguage ? '*' : '' }}</span>
                            </label>
                            <input type="text" value="{{ $titleData[$lang] ?? '' }}" name="title[{{$lang}}]"
                                   id="intro-title-{{$lang}}" class="form-control" data-maxlength="100"
                                   placeholder="{{ translate('Enter Title') }}" {{$lang == $defaultLanguage ? 'required':''}}>
                            <div class="d-flex justify-content-end">
                                <span class="text-body-light"></span>
                            </div>
                        </div>
                        <div class="form-group mb-0">
                            <label class="form-label" for="intro-subtitle-{{$lang}}">
                                {{ translate('Subtitle') }}({{strtoupper($lang)}})
                            </label>
                            <textarea name="sub_title[{{$lang}}]" id="intro-subtitle-{{$lang}}" class="form-control h-90px" data-maxlength="200"
                                      placeholder="{{ translate('Enter Subtitle') }}">{{ $subTitleData[$lang] ?? '' }}</textarea>
                            <div class="d-flex justify-content-end">
                                <span class="text-body-light"></span>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
            <div class="d-flex justify-content-end gap-3 mt-4">
                <div class="d-flex gap-2 gap-sm-3">
                    <button type="reset" class="btn btn-secondary min-w-120">
                        {{ translate('Reset') }}
                    </button>
                    <button type="submit" class="btn btn-primary min-w-120">
                        @if($titleData || $subTitleData)
                            {{ translate('Update') }}
                        @else
                            {{ translate('Save') }}
                        @endif
                    </button>
                </div>
            </div>
        </div>
    </form>
</div>
