<?php

use App\Services\New\Ledger\Reconcilers\CustomerWalletReconciler;
use App\Services\New\Ledger\Reconcilers\DeliverymanWalletReconciler;
use App\Services\New\Ledger\Reconcilers\SellerWalletReconciler;

return [
    'enabled' => env('LEDGER_ENABLED', true),

    'database' => [
        'connection' => env('LEDGER_DB_CONNECTION'),
        'table_prefix' => 'ledger_',
        'run_migrations' => false,
        'immutable_triggers' => env('LEDGER_IMMUTABLE_TRIGGERS', false),
    ],

    'currency' => env('LEDGER_CURRENCY', 'USD'),

    'rounding' => [
        'tolerance' => '0.000010',
    ],

    'accounts' => [
        'rounding' => null,
        'opening_balance_equity' => null,
        'retained_earnings' => null,
    ],

    'numbering' => [
        'strategy' => 'gapless',
        'format' => 'JV-{Y}-{number}',
        'pad' => 8,
        'reset' => 'yearly',
    ],

    'balances' => [
        'track' => 'party',
    ],

    'idempotency' => [
        'required' => true,
        'strict' => true,
    ],

    'strict_parties' => true,

    'posting' => [
        'attempts' => 3,
    ],

    'chart' => 'marketplace',

    'live_posting' => env('LEDGER_LIVE_POSTING', true),

    'reconcilers' => [
        SellerWalletReconciler::class,
        DeliverymanWalletReconciler::class,
        CustomerWalletReconciler::class,
    ],

    'routes' => [
        'enabled' => env('LEDGER_ROUTES', false),
        'prefix' => 'api/ledger',
        'middleware' => ['api', 'auth'],
        'gates' => [
            'view' => 'viewLedger',
            'manage' => 'manageLedger',
        ],
    ],

];
