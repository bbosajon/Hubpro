<?php

namespace Tests\Feature\Deliveryman;

use App\Events\VendorRegistrationEvent;
use App\Models\Admin;
use App\Models\DeliveryMan;
use App\Models\Seller;
use App\Services\New\VendorService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class SuspendedVendorDeliveryManAccessTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    private const PROFILE_URI = 'api/v6/delivery-man/profile';

    private const LOGIN_URI = 'api/v6/delivery-man/auth/login';

    private const PASSWORD = 'Rider#Pass123';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
        Event::fake([VendorRegistrationEvent::class]);
    }

    public static function blockedStatuses(): array
    {
        return [
            'suspended' => [VendorService::STATUS_SUSPENDED],
            'rejected' => [VendorService::STATUS_REJECTED],
            'pending' => [VendorService::STATUS_PENDING],
        ];
    }

    #[DataProvider('blockedStatuses')]
    public function test_a_delivery_man_of_a_vendor_that_is_not_approved_is_refused_by_the_app_guard(string $status): void
    {
        $seller = $this->approvedSeller();
        $deliveryMan = $this->createDeliveryMan(sellerId: $seller->id);
        $headers = $this->deliveryManHeaders($deliveryMan);

        DB::table('sellers')->where('id', $seller->id)->update(['status' => $status]);

        $this->getJson(self::PROFILE_URI, $headers)
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'account_inactive_403');
    }

    public function test_a_delivery_man_of_a_suspended_vendor_is_refused_on_the_wholesale_delivery_routes(): void
    {
        if (! collect(Route::getRoutes()->getRoutes())->contains(fn ($route): bool => $route->uri() === 'api/v6/wholesale/delivery-man/orders')) {
            $this->markTestSkipped('Wholesale delivery-man routes are not registered.');
        }

        $seller = $this->approvedSeller();
        $deliveryMan = $this->createDeliveryMan(sellerId: $seller->id);
        $headers = $this->deliveryManHeaders($deliveryMan);

        DB::table('sellers')->where('id', $seller->id)->update(['status' => VendorService::STATUS_SUSPENDED]);

        $this->getJson('api/v6/wholesale/delivery-man/orders', $headers)
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'account_inactive_403');
        $this->putJson('api/v6/wholesale/delivery-man/orders/1/status', ['order_status' => 'delivered'], $headers)
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'account_inactive_403');
    }

    public function test_a_delivery_man_of_a_suspended_vendor_cannot_log_in(): void
    {
        $seller = $this->approvedSeller();
        $deliveryMan = $this->createDeliveryMan(sellerId: $seller->id);

        DB::table('sellers')->where('id', $seller->id)->update(['status' => VendorService::STATUS_SUSPENDED]);

        $this->postJson(self::LOGIN_URI, ['phone' => $deliveryMan->phone, 'password' => self::PASSWORD])
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'account_inactive_403');

        $this->assertNull(DB::table('delivery_men')->where('id', $deliveryMan->id)->value('auth_token'));
    }

    public function test_a_delivery_man_of_an_approved_vendor_and_an_in_house_one_keep_access(): void
    {
        $vendorDeliveryMan = $this->createDeliveryMan(sellerId: $this->approvedSeller()->id);
        $inHouseDeliveryMan = $this->createDeliveryMan(sellerId: 0);

        $this->getJson(self::PROFILE_URI, $this->deliveryManHeaders($vendorDeliveryMan))->assertOk();
        $this->getJson(self::PROFILE_URI, $this->deliveryManHeaders($inHouseDeliveryMan))->assertOk();
        $this->postJson(self::LOGIN_URI, ['phone' => $vendorDeliveryMan->phone, 'password' => self::PASSWORD])->assertOk();
    }

    public function test_suspending_a_vendor_signs_out_its_delivery_men_only(): void
    {
        $seller = $this->approvedSeller();
        $vendorDeliveryMan = $this->createDeliveryMan(sellerId: $seller->id);
        $inHouseDeliveryMan = $this->createDeliveryMan(sellerId: 0);
        $this->deliveryManHeaders($vendorDeliveryMan);
        $inHouseHeaders = $this->deliveryManHeaders($inHouseDeliveryMan);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.vendors.update-status'), ['id' => $seller->id, 'status' => VendorService::STATUS_SUSPENDED])
            ->assertRedirect();

        $this->assertSame(VendorService::STATUS_SUSPENDED, DB::table('sellers')->where('id', $seller->id)->value('status'));
        $this->assertNull(DB::table('delivery_men')->where('id', $vendorDeliveryMan->id)->value('auth_token'));
        $this->assertNull(DB::table('delivery_men')->where('id', $vendorDeliveryMan->id)->value('fcm_token'));
        $this->assertNotNull(DB::table('delivery_men')->where('id', $inHouseDeliveryMan->id)->value('fcm_token'));
        $this->getJson(self::PROFILE_URI, $inHouseHeaders)->assertOk();
    }

    private function createDeliveryMan(int $sellerId): DeliveryMan
    {
        $deliveryMan = new DeliveryMan;
        $deliveryMan->forceFill([
            'seller_id' => $sellerId,
            'f_name' => 'Suspended',
            'l_name' => 'Rider',
            'country_code' => '+880',
            'phone' => '1'.random_int(100000000, 999999999),
            'email' => 'suspended-vendor-rider-'.Str::lower(Str::random(10)).'@example.test',
            'password' => bcrypt(self::PASSWORD),
            'is_active' => 1,
            'fcm_token' => 'fcm-'.Str::random(20),
        ])->save();

        return $deliveryMan;
    }

    private function approvedSeller(): Seller
    {
        return $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', self::IN_HOUSE_SELLER_ID)->orderBy('id')->first(),
            'approved seller',
        );
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
    }
}
