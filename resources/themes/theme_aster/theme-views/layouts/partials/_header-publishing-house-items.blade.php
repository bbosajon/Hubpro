@foreach($web_config['publishing_houses_header']->slice($publishingHouseOffset, $publishingHouseLimit) as $publishingHouseItem)
    @continue($publishingHouseItem['name'] == 'Unknown')
    <a href="{{ route('products',['data_from' => 'publishing_house', 'publishing_house_id'=> $publishingHouseItem['id'], 'product_type' => 'digital', 'page' => 1]) }}"
       class="media gap-3 align-items-center border-bottom">
        <div class="media-body text-truncate width--7rem">{{ $publishingHouseItem['name'] }}</div>
    </a>
@endforeach
