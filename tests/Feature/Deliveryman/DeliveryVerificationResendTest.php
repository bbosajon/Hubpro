<?php

namespace Tests\Feature\Deliveryman;

use App\Enums\BusinessModule;
use App\Jobs\SendPushNotificationJob;
use App\Models\DeliveryMan;
use App\Models\Order;
use App\Models\User;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DeliveryVerificationResendTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const EXISTING_CODE = '482913';

    private const PUSH_CLIENT_EMAIL = 'delivery-resend@example.com';

    private const DEVICE_TOKEN = 'resend-device-token';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
        Queue::fake();
    }

    public function test_a_refused_resend_to_a_guest_order_keeps_the_code_the_customer_holds(): void
    {
        $deliveryMan = $this->createDeliveryMan();
        $order = $this->createOrder(deliveryMan: $deliveryMan, attributes: ['customer_id' => null, 'is_guest' => 1]);

        $this->sendCode(order: $order, deliveryMan: $deliveryMan)
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'delivery_verification_code_send_failed_403');

        $this->assertSame(self::EXISTING_CODE, (string) $order->refresh()->verification_code);
        Queue::assertNotPushed(SendPushNotificationJob::class);
    }

    public function test_a_refused_resend_to_a_customer_without_a_device_token_keeps_the_code(): void
    {
        $deliveryMan = $this->createDeliveryMan();
        $customer = $this->createCustomer(deviceToken: null);
        $order = $this->createOrder(deliveryMan: $deliveryMan, attributes: ['customer_id' => $customer->id, 'is_guest' => 0]);

        $this->sendCode(order: $order, deliveryMan: $deliveryMan)
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'delivery_verification_code_send_failed_403');

        $this->assertSame(self::EXISTING_CODE, (string) $order->refresh()->verification_code);
        Queue::assertNotPushed(SendPushNotificationJob::class);
    }

    public function test_an_allowed_resend_pushes_the_new_code_inside_the_request_and_then_stores_it(): void
    {
        $this->givenPushCredentials();
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'projects/resend/messages/1'], 200)]);
        $deliveryMan = $this->createDeliveryMan();
        $customer = $this->createCustomer(deviceToken: self::DEVICE_TOKEN);
        $order = $this->createOrder(deliveryMan: $deliveryMan, attributes: ['customer_id' => $customer->id, 'is_guest' => 0]);

        $this->sendCode(order: $order, deliveryMan: $deliveryMan)
            ->assertOk()
            ->assertJsonPath('identical_code', 'delivery_verification_code_sent_200');

        $storedCode = (string) $order->refresh()->verification_code;
        $this->assertMatchesRegularExpression('/^\d{6}$/', $storedCode);
        $this->assertNotSame(self::EXISTING_CODE, $storedCode);
        Http::assertSent(fn (HttpRequest $request): bool => $request['message']['token'] === self::DEVICE_TOKEN
            && str_contains($request['message']['data']['body'], $storedCode));
        Queue::assertNotPushed(SendPushNotificationJob::class);
    }

    public function test_a_failed_push_answers_send_failed_and_keeps_the_code_the_customer_holds(): void
    {
        $this->givenPushCredentials();
        Http::fake(['fcm.googleapis.com/*' => Http::response(['error' => ['status' => 'UNAVAILABLE']], 503)]);
        $deliveryMan = $this->createDeliveryMan();
        $customer = $this->createCustomer(deviceToken: self::DEVICE_TOKEN);
        $order = $this->createOrder(deliveryMan: $deliveryMan, attributes: ['customer_id' => $customer->id, 'is_guest' => 0]);

        $this->sendCode(order: $order, deliveryMan: $deliveryMan)
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'delivery_verification_code_send_failed_403');

        $this->assertSame(self::EXISTING_CODE, (string) $order->refresh()->verification_code);
        Queue::assertNotPushed(SendPushNotificationJob::class);
    }

    private function givenPushCredentials(): void
    {
        RequestMemo::forget(key: 'web-config:value:push_notification_key');
        RequestMemo::remember(key: 'web-config:value:push_notification_key', resolver: fn () => [
            'project_id' => 'delivery-resend',
            'client_email' => self::PUSH_CLIENT_EMAIL,
            'private_key' => 'unused-because-the-access-token-is-cached',
        ]);

        Cache::put('fcm_access_token_'.md5(self::PUSH_CLIENT_EMAIL), 'delivery-resend-access-token', 600);
    }

    private function sendCode(Order $order, DeliveryMan $deliveryMan): TestResponse
    {
        return $this->postJson('api/v6/delivery-man/orders/'.$order->id.'/verification-code', [], $this->deliveryManHeaders($deliveryMan));
    }

    private function createOrder(DeliveryMan $deliveryMan, array $attributes): Order
    {
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'business_module' => BusinessModule::RETAIL,
            'order_type' => 'default_type',
            'order_group_id' => 'resend-code-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_OUT_FOR_DELIVERY,
            'delivery_man_id' => $deliveryMan->id,
            'verification_code' => self::EXISTING_CODE,
            ...$attributes,
        ])->save();

        return $order;
    }

    private function createCustomer(?string $deviceToken): User
    {
        $template = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $customer = $template->replicate();
        $customer->forceFill([
            'email' => 'resend-code-'.Str::lower(Str::random(12)).'@example.test',
            'phone' => '01'.random_int(100000000, 999999999),
            'referral_code' => Str::upper(Str::random(10)),
            'cm_firebase_token' => $deviceToken,
        ])->save();

        return $customer;
    }

    private function createDeliveryMan(): DeliveryMan
    {
        $deliveryMan = new DeliveryMan;
        $deliveryMan->forceFill([
            'seller_id' => 0,
            'f_name' => 'Resend',
            'l_name' => 'Rider',
            'phone' => '01'.random_int(100000000, 999999999),
            'email' => 'resend-rider-'.Str::lower(Str::random(10)).'@example.test',
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
        ])->save();

        return $deliveryMan;
    }
}
