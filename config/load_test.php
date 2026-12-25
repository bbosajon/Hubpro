<?php

return [
    'default_rows' => 1000000,

    'max_placeholders_per_insert' => 60000,

    'max_rows_per_insert' => 5000,

    'parent_id_pool_size' => 5000,

    'fallback_parent_id_ceiling' => 1000,

    'manifest_path' => 'load-test/manifest.json',

    'excluded_tables' => [
        'migrations',
        'jobs',
        'job_batches',
        'failed_jobs',
        'sessions',
        'cache',
        'cache_locks',
        'password_resets',
        'password_reset_tokens',
        'personal_access_tokens',
        'oauth_*',
        'ledger_*',
        'business_settings',
        'addon_settings',
        'currencies',
        'login_setups',
        'admin_roles',
        'social_medias',
        'payment_requests',
    ],

    'parent_tables' => [
        'user_id' => 'users',
        'customer_id' => 'users',
        'winner_user_id' => 'users',
        'previous_user_id' => 'users',
        'edited_user_id' => 'users',
        'seller_id' => 'sellers',
        'shop_id' => 'shops',
        'admin_id' => 'admins',
        'approved_by_admin_id' => 'admins',
        'delivery_man_id' => 'delivery_men',
        'deliveryman_id' => 'delivery_men',
        'order_details_id' => 'order_details',
        'category_id' => 'categories',
        'sub_category_id' => 'categories',
        'sub_sub_category_id' => 'categories',
        'parent_id' => null,
        'shipping_address_id' => 'shipping_addresses',
        'billing_address_id' => 'shipping_addresses',
        'refund_request_id' => 'refund_requests',
        'refund_id' => 'refund_requests',
        'support_ticket_id' => 'support_tickets',
        'withdraw_method_id' => 'withdrawal_methods',
        'withdrawal_method_id' => 'withdrawal_methods',
    ],

    'column_values' => [
        'products' => [
            'added_by' => ['admin'],
            'user_id' => [1],
            'product_type' => ['physical'],
            'business_module' => ['retail'],
            'status' => [1],
            'request_status' => [1],
        ],
        'orders' => [
            'business_module' => ['retail'],
            'is_guest' => [0],
            'order_status' => ['pending', 'confirmed', 'processing', 'out_for_delivery', 'delivered', 'returned', 'failed', 'canceled'],
            'payment_status' => ['paid', 'unpaid'],
            'seller_is' => ['admin'],
            'seller_id' => [1],
        ],
        'carts' => [
            'business_module' => ['retail'],
            'is_guest' => [0],
            'seller_is' => ['admin'],
            'seller_id' => [1],
        ],
        'reviews' => [
            'status' => [1],
        ],
    ],

    'json_text_columns' => [
        'images',
        'color_image',
        'colors',
        'choice_options',
        'variation',
        'variations',
        'attributes',
        'category_ids',
        'digital_product_file_types',
        'digital_product_extensions',
        'meta_image',
        'product_details',
        'extra_info',
        'payment_info',
        'additional_data',
        'data',
        'attachment',
    ],

    'flag_columns' => [
        'status',
        'published',
        'featured',
        'request_status',
        'is_active',
    ],

    'benchmark' => [
        'iterations' => 5,

        'slow_threshold_ms' => 1000,

        'report_directory' => '.claude/reports',

        'guest_query' => ['guest_id' => 1],

        'endpoint_query' => [
            'api/v6/products/search' => ['name' => 'velvet'],
            'api/v6/products/suggestions' => ['name' => 'velvet'],
            'api/v6/wholesale/products/suggestions' => ['name' => 'velvet'],
            'api/v6/customer/shipping-methods' => ['seller_id' => 0, 'seller_is' => 'admin'],
            'api/v6/customer/cart/shipping-type' => ['seller_id' => 0, 'seller_is' => 'admin'],
        ],

        'guest_middleware' => ['apiGuestCheck'],

        'token_middleware' => [
            'auth:api' => 'customer',
            'v6_seller_auth' => 'vendor',
            'seller_api_auth' => 'vendor',
            'v6_delivery_man_auth' => 'deliveryman',
            'erp_token' => 'erp',
        ],

        'excluded_uri_patterns' => [
            'api/v6/*map*',
            'api/v6/*geocode*',
            'api/v6/*place*',
            'api/v6/*ai/*',
            'api/v6/*assistant*',
            'api/v6/*download*',
            'api/v6/*export*',
            'api/v6/*logout*',
        ],
    ],

    'sweep' => [
        'memory_limit' => '6G',

        'probe_memory_limit' => '2G',

        'attempts' => 40,

        'statement_timeout_ms' => 60000,

        'base_url' => 'http://'.(env('APP_HOST_DOMAIN') ?: '127.0.0.1').'/',

        'skipped_uri_pattern' => '#(delete|destroy|remove|status|toggle|logout|log-out|clear|approve|deny|reject|cancel|sync|run|generate|send|reset|refresh|import|install|activate|deactivate|publish|restore|export|download|pdf|excel|csv|print|invoice-download|update|store|verify|otp|callback|webhook|pay|payment|checkout|success|fail|cron|_debugbar|telescope|horizon|sanctum|oauth|login|register|forgot|social|swagger|playground|lang/|change-language|currency|set-|cache|backup|update-system|maintenance|captcha|auth/|redirect|test-|connection)#i',
    ],
];
