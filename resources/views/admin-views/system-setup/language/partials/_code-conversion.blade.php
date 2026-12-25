@if(count($pendingLanguageCodeConversions) > 0)
    <div class="bg-warning bg-opacity-10 fs-12 px-12 py-10 text-dark rounded d-flex flex-wrap gap-2 align-items-center justify-content-between mb-3">
        <div class="d-flex gap-2 align-items-center">
            <i class="fi fi-sr-triangle-warning text-warning"></i>
            <span>
                {{ translate('Some languages still use country codes instead of standard language codes.') }}
                @foreach($pendingLanguageCodeConversions as $pendingConversion)
                    <span class="fw-semibold">{{ $pendingConversion['name'] }}: {{ $pendingConversion['from'] }} → {{ $pendingConversion['to'] }}</span>@if(!$loop->last),@endif
                @endforeach
            </span>
        </div>
        <form action="{{ route('admin.settings.system-setup.language.convert-all') }}" method="post" class="mb-0">
            @csrf
            <button type="{{ getDemoModeFormButton(type: 'button') }}" class="btn btn-warning btn-sm text-nowrap {{ getDemoModeFormButton(type: 'class') }}">
                {{ translate('Convert now') }}
            </button>
        </form>
    </div>
@endif

@foreach($languageCodesNeedingReview as $reviewEntry)
    <div class="bg-danger bg-opacity-10 fs-12 px-12 py-10 text-dark rounded mb-3">
        <form action="{{ route('admin.settings.system-setup.language.convert-code') }}" method="post"
              class="d-flex flex-wrap gap-3 align-items-center justify-content-between mb-0">
            @csrf
            <input type="hidden" name="from" value="{{ $reviewEntry['from'] }}">
            <div class="d-flex gap-2 align-items-center">
                <i class="fi fi-sr-triangle-warning text-danger"></i>
                <span>
                    {{ translate('Choose the standard language for') }}
                    <span class="fw-semibold">{{ $reviewEntry['name'] }} ({{ $reviewEntry['from'] }})</span>
                </span>
            </div>
            <div class="d-flex gap-2 align-items-center flex-grow-1 flex-md-grow-0 min-w-200">
                <div class="flex-grow-1 min-w-200">
                    <select name="to" class="custom-select" data-placeholder="{{ translate('Choose language') }}" required>
                        <option></option>
                        @foreach($standardLanguageOptions as $standardCode => $standardLanguage)
                            <option value="{{ $standardCode }}">
                                {{ $standardLanguage['name'] }} — {{ $standardLanguage['native_name'] }} ({{ $standardCode }})
                            </option>
                        @endforeach
                    </select>
                </div>
                <button type="{{ getDemoModeFormButton(type: 'button') }}" class="btn btn-primary btn-sm text-nowrap {{ getDemoModeFormButton(type: 'class') }}">
                    {{ translate('Convert') }}
                </button>
            </div>
        </form>
    </div>
@endforeach
