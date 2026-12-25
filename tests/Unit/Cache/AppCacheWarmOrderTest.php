<?php

namespace Tests\Unit\Cache;

use App\Enums\CacheGroup;
use App\Events\AppCacheWarmRequestedEvent;
use PHPUnit\Framework\TestCase;

class AppCacheWarmOrderTest extends TestCase
{
    public function test_storefront_warmers_run_before_report_warmers_in_the_order_they_were_added(): void
    {
        $event = new AppCacheWarmRequestedEvent;
        $event->addWarmer(name: 'admin.dashboard', warm: fn () => null, groups: [CacheGroup::REPORTS]);
        $event->addWarmer(name: 'storefront.menus', warm: fn () => null);
        $event->addWarmer(name: 'vendor.report', warm: fn () => null, groups: [CacheGroup::VENDOR_REPORTS]);
        $event->addWarmer(name: 'storefront.home', warm: fn () => null);

        $this->assertSame(['storefront.menus', 'storefront.home', 'admin.dashboard', 'vendor.report'], array_keys($event->getWarmersStorefrontFirst()));
        $this->assertSame(['admin.dashboard', 'storefront.menus', 'vendor.report', 'storefront.home'], array_keys($event->warmers));
    }

    public function test_a_group_refresh_keeps_only_the_warmers_of_that_group(): void
    {
        $event = new AppCacheWarmRequestedEvent(group: CacheGroup::REPORTS);
        $event->addWarmer(name: 'admin.dashboard', warm: fn () => null, groups: [CacheGroup::REPORTS]);
        $event->addWarmer(name: 'storefront.menus', warm: fn () => null);

        $this->assertSame(['admin.dashboard'], array_keys($event->getWarmersStorefrontFirst()));
    }
}
