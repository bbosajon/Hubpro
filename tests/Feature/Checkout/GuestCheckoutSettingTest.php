<?php

namespace Tests\Feature\Checkout;

use App\Enums\SessionKey;
use App\Services\New\OrderService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class GuestCheckoutSettingTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const GUEST_ID = 987654;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->pinBusinessSettings(settings: ['guest_checkout' => 0, 'cash_on_delivery' => json_encode(['status' => '1'])]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_guest_cannot_place_a_cash_on_delivery_order_while_guest_checkout_is_off(): void
    {
        $response = $this->withSession(['guest_id' => self::GUEST_ID, 'address_id' => 1, 'billing_address_id' => 1])
            ->post(route('checkout-complete'), ['payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY]);

        $response->assertRedirect(route('shop-cart'));
        $this->assertContains(translate('Please sign in to place your order'), session(SessionKey::CHECKOUT_BLOCKERS)['messages'] ?? []);
        $this->assertFalse(DB::table('orders')->where(['customer_id' => self::GUEST_ID, 'is_guest' => 1])->exists());
    }

    public function test_a_guest_cannot_place_a_wallet_order_while_guest_checkout_is_off(): void
    {
        $this->withSession(['guest_id' => self::GUEST_ID, 'address_id' => 1, 'billing_address_id' => 1])
            ->post(route('checkout-complete-wallet'))
            ->assertRedirect(route('shop-cart'));

        $this->assertContains(translate('Please sign in to place your order'), session(SessionKey::CHECKOUT_BLOCKERS)['messages'] ?? []);
    }
}
