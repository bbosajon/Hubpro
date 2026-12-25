<?php

namespace Tests\Feature\Deliveryman;

use App\Http\Controllers\RestAPI\v6\Deliveryman\DeliveryVerificationController;
use App\Models\User;
use App\Services\New\OrderDeliveryVerificationService;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Mockery\MockInterface;
use Modules\Wholesale\app\Http\Controllers\RestAPI\v6\Deliveryman\DeliveryVerificationController as WholesaleDeliveryVerificationController;
use Modules\Wholesale\app\Services\OrderService as WholesaleOrderService;
use Tests\TestCase;

class DeliveryVerificationCodePushTest extends TestCase
{
    private const PUSH_CLIENT_EMAIL = 'delivery-code-push@example.com';

    private const VERIFICATION_CODE = '123456';

    private const CUSTOMER_TOKEN = 'customer-device-token';

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->givenPushCredentials();
    }

    public function test_the_core_code_is_pushed_inside_the_request_and_saved_after_the_push(): void
    {
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'projects/delivery/messages/1'], 200)]);
        $orderService = $this->orderServiceMock(class: OrderService::class, isSaved: true);

        $response = (new DeliveryVerificationController($orderService, Mockery::mock(OrderDeliveryVerificationService::class)))
            ->sendVerificationCode($this->deliverymanRequest(), 1);

        $this->assertSame('delivery_verification_code_sent_200', $response->getData(true)['identical_code']);
        $this->assertCodePushedOnce(withBusinessModule: false);
        Queue::assertNothingPushed();
    }

    public function test_the_wholesale_code_is_pushed_inside_the_request_and_saved_after_the_push(): void
    {
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'projects/delivery/messages/1'], 200)]);
        $orderService = $this->orderServiceMock(class: WholesaleOrderService::class, isSaved: true);

        $response = (new WholesaleDeliveryVerificationController($orderService, Mockery::mock(OrderDeliveryVerificationService::class)))
            ->sendVerificationCode($this->deliverymanRequest(), 1);

        $this->assertSame('delivery_verification_code_sent_200', $response->getData(true)['identical_code']);
        $this->assertCodePushedOnce(withBusinessModule: true);
        Queue::assertNothingPushed();
    }

    public function test_a_failed_push_answers_send_failed_and_keeps_the_code_the_customer_already_holds(): void
    {
        Http::fake(['fcm.googleapis.com/*' => Http::response(['error' => ['status' => 'UNAVAILABLE']], 503)]);
        $orderService = $this->orderServiceMock(class: OrderService::class, isSaved: null);

        $response = (new DeliveryVerificationController($orderService, Mockery::mock(OrderDeliveryVerificationService::class)))
            ->sendVerificationCode($this->deliverymanRequest(), 1);

        $this->assertSame('delivery_verification_code_send_failed_403', $response->getData(true)['identical_code']);
        Queue::assertNothingPushed();
    }

    private function orderServiceMock(string $class, ?bool $isSaved): MockInterface
    {
        $order = $this->orderWithCustomer();
        $service = Mockery::mock($class);
        $service->shouldReceive('findForDeliveryman')->andReturn($order);
        $service->shouldReceive('generateDeliveryVerificationCode')->once()->andReturn(self::VERIFICATION_CODE);

        if ($isSaved === null) {
            $service->shouldNotReceive('saveDeliveryVerificationCode');
        } else {
            $service->shouldReceive('saveDeliveryVerificationCode')->once()->with($order, self::VERIFICATION_CODE)->andReturn($isSaved);
        }

        return $service;
    }

    private function orderWithCustomer(): Model
    {
        $customer = new User(['cm_firebase_token' => self::CUSTOMER_TOKEN, 'app_language' => 'en']);
        $order = new class extends Model
        {
            protected $guarded = [];
        };
        $order->forceFill(['id' => 77, 'is_guest' => 0]);
        $order->setRelation('customer', $customer);

        return $order;
    }

    private function deliverymanRequest(): Request
    {
        $request = new Request;
        $request->attributes->set('delivery_man', (object) ['id' => 5]);

        return $request;
    }

    private function assertCodePushedOnce(bool $withBusinessModule): void
    {
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request): bool => $request['message']['token'] === self::CUSTOMER_TOKEN
            && $request['message']['data']['order_id'] === '77'
            && str_contains($request['message']['data']['body'], self::VERIFICATION_CODE)
            && (($request['message']['data']['business_module'] ?? '') !== '') === $withBusinessModule);
    }

    private function givenPushCredentials(): void
    {
        RequestMemo::forget(key: 'web-config:value:push_notification_key');
        RequestMemo::remember(key: 'web-config:value:push_notification_key', resolver: fn () => [
            'project_id' => 'delivery-code-push',
            'client_email' => self::PUSH_CLIENT_EMAIL,
            'private_key' => 'unused-because-the-access-token-is-cached',
        ]);

        Cache::put('fcm_access_token_'.md5(self::PUSH_CLIENT_EMAIL), 'delivery-code-access-token', 600);
    }
}
