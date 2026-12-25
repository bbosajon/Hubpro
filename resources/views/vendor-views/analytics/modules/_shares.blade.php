<div class="bo-section-label mb-1">{{ translate('Share of sales and earnings') }}</div>
<div class="bo-section-caption">{{ translate('Each module as a share of your combined total, so the shares add up to 100%') }}</div>
<div class="row bo-vm-shares">
    @foreach($shares as $share)
        <div class="col-lg-6">
            <div class="bo-panel bo-vm-share">
                <h3 class="bo-panel__title mb-2">{{ $share['title'] }}</h3>
                <div class="bo-vm-share__split">
                    @foreach($share['rows'] as $row)
                        @if($row['share'] > 0)
                            <span class="bo-vm-share__part bo-vm-fill--{{ $row['key'] }}" style="width: {{ $row['share'] }}%" title="{{ $row['slice_title'] }}">{{ $row['share'] >= 12 ? $row['label'] : '' }}</span>
                        @endif
                    @endforeach
                </div>
                <div class="bo-vm-share__rows">
                    @foreach($share['rows'] as $row)
                        <div class="bo-vm-share__row">
                            <div class="bo-vm-share__head">
                                <span class="bo-status__pill bo-module-pill--{{ $row['key'] }}">{{ $row['label'] }}</span>
                                <span class="bo-vm-share__figures"><span class="bo-vm-share__percent">{{ $row['share_label'] }}</span>@include('admin-views.analytics.partials._growth-badge', ['growth' => $row['growth']])<strong class="bo-vm-share__amount" title="{{ $row['full_amount'] ?? '' }}">{{ $row['amount'] }}</strong></span>
                            </div>
                            <span class="bo-bar__track d-block"><span class="bo-bar__fill bo-vm-fill--{{ $row['key'] }} d-block" style="width: {{ $row['share'] ?? 0 }}%"></span></span>
                        </div>
                    @endforeach
                </div>
                @if($share['note'])
                    <div class="bo-section-caption mb-0 mt-2">{{ $share['note'] }}</div>
                @endif
            </div>
        </div>
    @endforeach
</div>
