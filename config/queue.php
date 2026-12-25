<?php

$workerTimeout = 240;

$workerMaxTime = 55;

$workerMutexMinutes = (int) ceil(($workerMaxTime + $workerTimeout) / 60) + 1;

return [

    'default' => env('QUEUE_CONNECTION', 'sync'),

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 300,
            'after_commit' => true,
        ],

        'database_exports' => [
            'driver' => 'database',
            'table' => 'jobs',
            'queue' => 'exports',
            'retry_after' => 2000,
            'after_commit' => true,
        ],

        'beanstalkd' => [
            'driver' => 'beanstalkd',
            'host' => 'localhost',
            'queue' => 'default',
            'retry_after' => 90,
            'block_for' => 0,
            'after_commit' => true,
        ],

        'sqs' => [
            'driver' => 'sqs',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'prefix' => env('SQS_PREFIX', 'https://sqs.us-east-1.amazonaws.com/your-account-id'),
            'queue' => env('SQS_QUEUE', 'your-queue-name'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'after_commit' => true,
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => 'default',
            'queue' => env('REDIS_QUEUE', 'default'),
            'retry_after' => 90,
            'block_for' => null,
            'after_commit' => true,
        ],

    ],

    'workers' => [
        'high' => [
            'connection' => 'database',
            'queues' => ['high'],
            'tries' => 3,
            'timeout' => $workerTimeout,
            'max_time' => $workerMaxTime,
            'mutex_minutes' => $workerMutexMinutes,
        ],
        'default' => [
            'connection' => 'database',
            'queues' => ['default', 'low'],
            'tries' => 3,
            'timeout' => $workerTimeout,
            'max_time' => $workerMaxTime,
            'mutex_minutes' => $workerMutexMinutes,
        ],
        'auctions' => [
            'connection' => 'database',
            'queues' => ['auctions', 'auction_bids', 'auction_notifications'],
            'tries' => 3,
            'timeout' => $workerTimeout,
            'max_time' => $workerMaxTime,
            'mutex_minutes' => $workerMutexMinutes,
        ],
        'exports' => [
            'connection' => 'database_exports',
            'queues' => ['exports'],
            'tries' => 1,
            'timeout' => 1800,
            'max_time' => 1800,
            'memory' => 1024,
            'mutex_minutes' => 65,
        ],
    ],

    'scheduled_worker' => (bool) env('QUEUE_SCHEDULED_WORKER', true),

    'busy_threshold' => 1000,

    'busy_thresholds' => [
        'high' => 50,
        'auction_bids' => 50,
    ],

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database'),
        'database' => env('DB_CONNECTION', 'mysql'),
        'table' => 'failed_jobs',
    ],

];
