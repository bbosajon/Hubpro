@foreach($homeCategories as $category)
    @include('web-views.partials._category-wise-product', ['decimal_point_settings' => $decimal_point_settings])
@endforeach
