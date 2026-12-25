<?php

use App\Services\New\AdvancedSearch\AdvancedSearchRecordService;

return [

    'driver' => env('SEARCH_DRIVER', 'fulltext'),

    'fulltext_min_token_size' => (int) env('SEARCH_FULLTEXT_MIN_TOKEN_SIZE', 3),

    'fulltext_max_token_size' => (int) env('SEARCH_FULLTEXT_MAX_TOKEN_SIZE', 84),

    'vendor_scan_row_limit' => (int) env('SEARCH_VENDOR_SCAN_ROW_LIMIT', AdvancedSearchRecordService::DEFAULT_VENDOR_SCAN_ROW_LIMIT),

    'fulltext_stopwords' => [
        'a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i', 'in', 'is',
        'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who', 'will',
        'with', 'und', 'www',
    ],

];
