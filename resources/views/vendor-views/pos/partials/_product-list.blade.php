@foreach($products as $product)
    @include('shared.pos._single-product', ['product' => $product])
@endforeach
