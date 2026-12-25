<?php

use App\Builder\BuilderScopeResolver;
use App\Builder\CapabilityProvider;
use App\Builder\CartProvider;
use App\Builder\CategoryProvider;
use App\Builder\CheckoutProvider;
use App\Builder\ContactProvider;
use App\Builder\CouponProvider;
use App\Builder\CurrencyProvider;
use App\Builder\CustomerAuthProvider;
use App\Builder\InboxProvider;
use App\Builder\ItemProvider;
use App\Builder\LocaleProvider;
use App\Builder\LocationProvider;
use App\Builder\LoyaltyPointProvider;
use App\Builder\MaintenanceProvider;
use App\Builder\MediaUrlResolver;
use App\Builder\NewsletterProvider;
use App\Builder\OrderActionsProvider;
use App\Builder\OrderProvider;
use App\Builder\OrderTrackingProvider;
use App\Builder\PaymentMethodProvider;
use App\Builder\PushNotificationProvider;
use App\Builder\ReviewProvider;
use App\Builder\SettingsProvider;
use App\Builder\StorefrontScopeResolver;
use App\Builder\VendorAuthProvider;
use App\Builder\WalletProvider;
use App\Builder\WishlistProvider;

return [
    Modules\Builder\app\Contracts\BuilderScopeResolver::class => BuilderScopeResolver::class,
    Modules\Builder\app\Contracts\CapabilityProvider::class => CapabilityProvider::class,
    Modules\Builder\app\Contracts\CartProvider::class => CartProvider::class,
    Modules\Builder\app\Contracts\CategoryProvider::class => CategoryProvider::class,
    Modules\Builder\app\Contracts\CheckoutProvider::class => CheckoutProvider::class,
    Modules\Builder\app\Contracts\ContactProvider::class => ContactProvider::class,
    Modules\Builder\app\Contracts\CouponProvider::class => CouponProvider::class,
    Modules\Builder\app\Contracts\CurrencyProvider::class => CurrencyProvider::class,
    Modules\Builder\app\Contracts\CustomerAuthProvider::class => CustomerAuthProvider::class,
    Modules\Builder\app\Contracts\InboxProvider::class => InboxProvider::class,
    Modules\Builder\app\Contracts\ItemProvider::class => ItemProvider::class,
    Modules\Builder\app\Contracts\LocaleProvider::class => LocaleProvider::class,
    Modules\Builder\app\Contracts\LocationProvider::class => LocationProvider::class,
    Modules\Builder\app\Contracts\LoyaltyPointProvider::class => LoyaltyPointProvider::class,
    Modules\Builder\app\Contracts\MaintenanceProvider::class => MaintenanceProvider::class,
    Modules\Builder\app\Contracts\MediaUrlResolver::class => MediaUrlResolver::class,
    Modules\Builder\app\Contracts\NewsletterProvider::class => NewsletterProvider::class,
    Modules\Builder\app\Contracts\OrderActionsProvider::class => OrderActionsProvider::class,
    Modules\Builder\app\Contracts\OrderProvider::class => OrderProvider::class,
    Modules\Builder\app\Contracts\OrderTrackingProvider::class => OrderTrackingProvider::class,
    Modules\Builder\app\Contracts\PaymentMethodProvider::class => PaymentMethodProvider::class,
    Modules\Builder\app\Contracts\PushNotificationProvider::class => PushNotificationProvider::class,
    Modules\Builder\app\Contracts\ReviewProvider::class => ReviewProvider::class,
    Modules\Builder\app\Contracts\SettingsProvider::class => SettingsProvider::class,
    Modules\Builder\app\Contracts\StorefrontScopeResolver::class => StorefrontScopeResolver::class,
    Modules\Builder\app\Contracts\VendorAuthProvider::class => VendorAuthProvider::class,
    Modules\Builder\app\Contracts\WalletProvider::class => WalletProvider::class,
    Modules\Builder\app\Contracts\WishlistProvider::class => WishlistProvider::class,
];
