@include('layouts.admin.partials.offcanvas._view-guideline-button')

<div class="offcanvas offcanvas-end" tabindex="-1" id="offcanvasSetupGuide" aria-labelledby="offcanvasSetupGuideLabel"
     data-status="{{ request('offcanvasShow') && request('offcanvasShow') == 'offcanvasSetupGuide' ? 'show' : '' }}">
    <div class="offcanvas-header bg-body">
        <h3 class="mb-0" id="offcanvasSetupGuideLabel">{{ $pageTitle }}</h3>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="{{ translate('Close') }}"></button>
    </div>

    <div class="offcanvas-body">
        <div class="p-12 p-sm-20 bg-section rounded mb-3 mb-sm-20">
            <div class="d-flex gap-3 align-items-center justify-content-between overflow-hidden">
                <button class="btn-collapse d-flex gap-3 align-items-center bg-transparent border-0 p-0 {{ $guide['breakdowns'] === [] ? '' : 'collapsed' }}" type="button"
                        data-bs-toggle="collapse" data-bs-target="#collapseAnalyticsGuide_basics" aria-expanded="{{ $guide['breakdowns'] === [] ? 'true' : 'false' }}">
                    <div class="btn-collapse-icon border bg-light icon-btn rounded-circle text-dark collapsed">
                        <i class="fi fi-sr-angle-right"></i>
                    </div>
                    <span class="fw-bold text-start">{{ translate('How to read this page') }}</span>
                </button>
            </div>
            <div class="collapse mt-3 {{ $guide['breakdowns'] === [] ? 'show' : '' }}" id="collapseAnalyticsGuide_basics">
                <div class="card card-body">
                    @foreach($guide['basics'] as $basic)
                        <p class="fs-12">{{ $basic }}</p>
                    @endforeach
                </div>
            </div>
        </div>

        @foreach($guide['breakdowns'] as $breakdownIndex => $breakdown)
            <div class="p-12 p-sm-20 bg-section rounded mb-3 mb-sm-20">
                <div class="d-flex gap-3 align-items-center justify-content-between overflow-hidden">
                    <button class="btn-collapse d-flex gap-3 align-items-center bg-transparent border-0 p-0 {{ $breakdownIndex === 0 ? '' : 'collapsed' }}" type="button"
                            data-bs-toggle="collapse" data-bs-target="#collapseAnalyticsGuide_breakdown_{{ $breakdownIndex }}" aria-expanded="{{ $breakdownIndex === 0 ? 'true' : 'false' }}">
                        <div class="btn-collapse-icon border bg-light icon-btn rounded-circle text-dark collapsed">
                            <i class="fi fi-sr-angle-right"></i>
                        </div>
                        <span class="fw-bold text-start">{{ $breakdown['title'] }}</span>
                    </button>
                </div>
                <div class="collapse mt-3 {{ $breakdownIndex === 0 ? 'show' : '' }}" id="collapseAnalyticsGuide_breakdown_{{ $breakdownIndex }}">
                    <div class="card card-body">
                        @if($breakdown['caption'])
                            <p class="fs-12 text-muted">{{ $breakdown['caption'] }}</p>
                        @endif
                        @foreach($breakdown['lines'] as $line)
                            <div class="d-flex justify-content-between gap-3 fs-12 py-1 {{ $line['is_subtotal'] ? 'border-top fw-bold' : '' }}">
                                <span>{{ $line['label'] }}</span>
                                <span class="text-nowrap">{{ $line['amount'] }}</span>
                            </div>
                        @endforeach
                        <div class="d-flex justify-content-between gap-3 fs-12 pt-2 mt-1 border-top fw-bold">
                            <span>{{ $breakdown['total_label'] }}</span>
                            <span class="text-nowrap">= {{ $breakdown['total'] }}</span>
                        </div>
                    </div>
                </div>
            </div>
        @endforeach

        @foreach($guide['rows'] as $index => $row)
            <div class="p-12 p-sm-20 bg-section rounded mb-3 mb-sm-20">
                <div class="d-flex gap-3 align-items-center justify-content-between overflow-hidden">
                    <button class="btn-collapse d-flex gap-3 align-items-center bg-transparent border-0 p-0 collapsed" type="button"
                            data-bs-toggle="collapse" data-bs-target="#collapseAnalyticsGuide_{{ $index }}" aria-expanded="false">
                        <div class="btn-collapse-icon border bg-light icon-btn rounded-circle text-dark collapsed">
                            <i class="fi fi-sr-angle-right"></i>
                        </div>
                        <span class="fw-bold text-start">{{ $row['figure'] }}</span>
                    </button>
                </div>
                <div class="collapse mt-3" id="collapseAnalyticsGuide_{{ $index }}">
                    <div class="card card-body">
                        <p class="fs-12">{{ $row['formula'] }}</p>
                        @if($row['note'])
                            <p class="fs-12 text-muted mt-2 mb-0">{{ $row['note'] }}</p>
                        @endif
                    </div>
                </div>
            </div>
        @endforeach
    </div>
</div>
