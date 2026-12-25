<?php

namespace Tests\Feature\Vendor;

use App\Enums\BusinessModule;
use App\Models\Notification;
use App\Models\Seller;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class HeaderNotificationDropdownTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private Seller $seller;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->seller = Seller::query()->first() ?? $this->markTestSkipped('No seller in the test database.');
    }

    public function test_retail_dropdown_lists_seller_notifications_with_the_new_badge(): void
    {
        $notification = $this->createNotification(BusinessModule::RETAIL, 'Retail dropdown probe');

        $response = $this->actingAs($this->seller, 'seller')->get(route('vendor.retail.notification.list'));

        $response->assertOk();
        $response->assertSee('Retail dropdown probe');
        $response->assertSee('data-id="'.$notification->id.'"', false);
        $response->assertSee('notification_data_new_badge'.$notification->id, false);
        $response->assertSee(route('vendor.retail.notification.index'), false);
    }

    public function test_wholesale_dropdown_lists_notifications_and_points_at_the_wholesale_modal(): void
    {
        if (! getCheckAddonPublishedStatus(moduleName: 'Wholesale')) {
            $this->markTestSkipped('Wholesale addon is not published.');
        }

        $this->createNotification(BusinessModule::WHOLESALE, 'Wholesale dropdown probe');

        $response = $this->actingAs($this->seller, 'seller')->get(route('vendor.wholesale.notification.list'));

        $response->assertOk();
        $response->assertSee('Wholesale dropdown probe');
        $response->assertSee(route('vendor.wholesale.notification.view'), false);
    }

    public function test_dropdown_is_limited_to_twenty_items(): void
    {
        foreach (range(1, 22) as $index) {
            $this->createNotification(BusinessModule::RETAIL, 'Bulk probe '.$index);
        }

        $response = $this->actingAs($this->seller, 'seller')->get(route('vendor.retail.notification.list'));

        $this->assertSame(20, substr_count($response->getContent(), 'notification-data-view'));
    }

    private function createNotification(string $businessModule, string $title): Notification
    {
        return Notification::query()->create([
            'sent_by' => 'admin',
            'sent_to' => 'seller',
            'business_module' => $businessModule,
            'title' => $title,
            'description' => 'probe',
            'status' => 1,
        ]);
    }
}
