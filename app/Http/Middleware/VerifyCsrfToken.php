<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken as Middleware;

class VerifyCsrfToken extends Middleware
{
    protected $addHttpCookie = true;

    protected $except = [
        '/success', '/cancel', '/fail', '/ipn', '/bkash/*',
        '/paytabs-response',
        '/paytm*', 'payment/paytabs/callback*',
    ];
}
