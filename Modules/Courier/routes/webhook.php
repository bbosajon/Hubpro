<?php

use Illuminate\Support\Facades\Route;
use Modules\Courier\app\Http\Controllers\Webhook\CourierWebhookController;
use Modules\Courier\app\Providers\RouteServiceProvider;

$prefix = config('courier.webhook.route_prefix', 'courier/webhook');

Route::post($prefix.'/{provider}/{owner?}', [CourierWebhookController::class, 'handle'])
    ->middleware('throttle:'.RouteServiceProvider::LIMITER_WEBHOOK)
    ->name('courier.webhook');
