<div class="bo-section-head">
    <div class="bo-section-label mb-0">{{ translate('Marketing summary') }}</div>
</div>
<div class="bo-marketing">
    @foreach($marketing as $card)
        <div class="bo-card bo-marketing__card bo-marketing__card--{{ $card['tone'] }}">
            <div class="bo-marketing__head">
                <span class="bo-marketing__title">{{ $card['title'] }}</span>
                <a href="{{ $card['url'] }}" class="bo-section-link">{{ translate('View') }} <i class="fi fi-rr-arrow-small-right"></i></a>
            </div>
            <div class="bo-marketing__stats">
                @foreach($card['stats'] as $stat)
                    <div>
                        <div class="bo-marketing__stat-label">{{ $stat[0] }}</div>
                        <div class="bo-marketing__stat-value" @isset($stat[2]) title="{{ $stat[2] }}" @endisset>{{ $stat[1] }}</div>
                    </div>
                @endforeach
            </div>
        </div>
    @endforeach
</div>
