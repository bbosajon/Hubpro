<?php

namespace Tests\Feature\Api\V6;

use App\Enums\BusinessModule;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class OrderTrackingNotFoundTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const WRONG_PHONE = '+000000000001';

    private bool $validatedKeyPermissions;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->validatedKeyPermissions = Passport::$validateKeyPermissions;
        Passport::$validateKeyPermissions = false;
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = $this->validatedKeyPermissions;

        parent::tearDown();
    }

    #[Test]
    public function retail_tracking_with_an_unknown_id_or_a_wrong_phone_answers_an_error_envelope(): void
    {
        [$order, $customer] = $this->findCustomerOrder(module: BusinessModule::RETAIL);

        $this->assertTrackingRejected($this->postJson('api/v6/orders/track', ['order_id' => $this->unknownOrderId(), 'phone_number' => (string) $customer->phone], ['lang' => 'en']));
        $this->assertTrackingRejected($this->postJson('api/v6/orders/track', ['order_id' => $order->id, 'phone_number' => self::WRONG_PHONE], ['lang' => 'en']));
        $this->assertTrackingRejected($this->postJson('api/v6/orders/track', ['order_id' => $order->id], ['lang' => 'en']));
        $this->assertTrackingRejected($this->getJson('api/v6/orders/'.$order->id.'/tracking?phone_number='.urlencode(self::WRONG_PHONE), ['lang' => 'en']));
        $this->assertTrackingRejected($this->getJson('api/v6/orders/'.$order->id.'/status-history?phone_number='.urlencode(self::WRONG_PHONE), ['lang' => 'en']));

        $this->postJson('api/v6/orders/track', ['order_id' => $order->id, 'phone_number' => (string) $customer->phone], ['lang' => 'en'])
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200');
    }

    #[Test]
    public function wholesale_tracking_with_an_unknown_id_or_a_wrong_phone_answers_an_error_envelope(): void
    {
        [$order] = $this->findCustomerOrder(module: BusinessModule::WHOLESALE);

        $this->assertTrackingRejected($this->postJson('api/v6/wholesale/orders/track', ['order_id' => $this->unknownOrderId(), 'phone_number' => self::WRONG_PHONE], ['lang' => 'en']));
        $this->assertTrackingRejected($this->postJson('api/v6/wholesale/orders/track', ['order_id' => $order->id, 'phone_number' => self::WRONG_PHONE], ['lang' => 'en']));
        $this->assertTrackingRejected($this->getJson('api/v6/wholesale/orders/'.$order->id.'/tracking?phone_number='.urlencode(self::WRONG_PHONE), ['lang' => 'en']));
        $this->assertTrackingRejected($this->getJson('api/v6/wholesale/orders/'.$order->id.'/status-history?phone_number='.urlencode(self::WRONG_PHONE), ['lang' => 'en']));
    }

    private function assertTrackingRejected(TestResponse $response): void
    {
        $response->assertUnprocessable()
            ->assertJsonPath('identical_code', 'order_tracking_not_found_422')
            ->assertJsonPath('message', 'Invalid Order Id or Phone Number')
            ->assertJsonPath('content', null)
            ->assertJsonPath('errors', []);
    }

    private function unknownOrderId(): int
    {
        return (int) Order::query()->max('id') + 1000;
    }

    private function findCustomerOrder(string $module): array
    {
        $order = $this->requireFixture(
            Order::query()
                ->where('business_module', $module)
                ->where('is_guest', 0)
                ->where('order_type', 'default_type')
                ->where('customer_id', '>', 0)
                ->whereHas('customer', fn ($query) => $query->whereNotNull('phone')->where('phone', '!=', ''))
                ->orderBy('id')
                ->first(),
            $module.' order of a customer with a phone',
        );

        return [$order, User::query()->findOrFail($order->customer_id)];
    }
}
