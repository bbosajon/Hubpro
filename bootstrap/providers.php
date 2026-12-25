<?php

use App\Providers\AppServiceProvider;
use App\Providers\BuilderBindingServiceProvider;
use App\Providers\FirebaseServiceProvider;
use App\Providers\LedgerObserverServiceProvider;
use App\Providers\MailConfigServiceProvider;
use App\Providers\ObserverServiceProvider;
use App\Providers\RouteServiceProvider;
use App\Providers\SocialLoginServiceProvider;
use App\Providers\ThemeServiceProvider;
use Intervention\Image\ImageServiceProvider;

return [
    AppServiceProvider::class,
    FirebaseServiceProvider::class,
    RouteServiceProvider::class,
    MailConfigServiceProvider::class,
    ThemeServiceProvider::class,
    SocialLoginServiceProvider::class,
    BuilderBindingServiceProvider::class,
    ObserverServiceProvider::class,
    LedgerObserverServiceProvider::class,

    ImageServiceProvider::class,
];
