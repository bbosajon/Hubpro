<?php

return [

    'sort_source' => env('PRODUCT_SORT_SOURCE', 'denormalized'),

    'sort_window_min_total' => (int) env('PRODUCT_SORT_WINDOW_MIN_TOTAL', 10000),

    'keyword_match_limit' => (int) env('PRODUCT_KEYWORD_MATCH_LIMIT', 10000),

];
