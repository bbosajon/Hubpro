<?php

return [

    'name' => 'AI',

    'thumbnail' => getModuleDynamicAsset(path: 'public/Modules/AI/module-assets/thumbnail.png'),

    'dev_sample_image_url' => env('AI_DEV_SAMPLE_IMAGE_URL', 'https://images.unsplash.com/photo-1521572163474-6864f9cf17ab?w=600'),

    'connect_timeout' => (float) env('AI_CONNECT_TIMEOUT', 5),
    'request_timeout' => (float) env('AI_REQUEST_TIMEOUT', 60),
    'image_request_timeout' => (float) env('AI_IMAGE_REQUEST_TIMEOUT', 90),
];
