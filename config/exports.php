<?php

use App\Services\New\ReportExportService;

return [
    'queue_threshold' => (int) env('EXPORT_QUEUE_THRESHOLD', 5000),

    'disk' => env('EXPORT_DISK', 'local'),

    'directory' => 'report-exports',

    'retention_days' => (int) env('EXPORT_RETENTION_DAYS', 7),

    'stale_queued_minutes' => (int) ceil((float) env('EXPORT_STALE_QUEUED_MINUTES', ReportExportService::QUEUED_WAIT_MINUTES)),
];
