<?php

namespace Tests\Feature\Idempotency;

use App\Http\Middleware\IdempotencyKeyMiddleware;
use App\Models\Admin;
use App\Models\DeliveryMan;
use App\Models\DeliveryManTransaction;
use App\Models\DeliverymanWallet;
use App\Models\Seller;
use App\Models\WithdrawRequest;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class IdempotencyKeyMiddlewareTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const WITHDRAW_URI = 'api/v6/delivery-man/withdraws';

    private const CASH_IN_HAND = 500.0;

    private const WITHDRAWABLE = 500.0;

    private const MONEY_ROUTES = [
        'api/v6/seller/pos/orders',
        'api/v6/customer/loyalty/conversions',
        'api/v6/seller/withdraws',
        'api/v6/delivery-man/withdraws',
        'api/v6/seller/delivery-men/{id}/cash-collections',
        'admin/people/customer/wallet/add-fund',
        'admin/people/delivery-man/cash-receive/{id}',
        'vendor/delivery-man/wallet/cash-collect/{id}',
    ];

    private const LOW_IMPACT_ROUTES = [
        'api/v6/customer/chats/{type}/{id}/messages',
        'api/v6/seller/chats/{type}/{id}/messages',
        'api/v6/delivery-man/chats/{type}/{id}/messages',
        'api/v6/customer/support-tickets',
        'api/v6/customer/support-tickets/{id}/conversations',
        'api/v6/customer/addresses',
        'api/v6/contact-us',
        'api/v6/customer/reviews',
    ];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
    }

    public function test_a_withdraw_without_a_key_is_raised_every_time(): void
    {
        $deliveryMan = $this->deliveryManWithWallet(sellerId: 0);
        $headers = $this->deliveryManHeaders(deliveryMan: $deliveryMan);

        $this->postJson(self::WITHDRAW_URI, ['amount' => 50], $headers)->assertCreated()->assertHeaderMissing(IdempotencyKeyMiddleware::REPLAY_HEADER);
        $this->postJson(self::WITHDRAW_URI, ['amount' => 50], $headers)->assertCreated()->assertHeaderMissing(IdempotencyKeyMiddleware::REPLAY_HEADER);

        $this->assertSame(2, $this->withdrawCount(deliveryMan: $deliveryMan));
    }

    public function test_a_withdraw_retried_with_the_same_key_is_raised_once_and_replayed(): void
    {
        $deliveryMan = $this->deliveryManWithWallet(sellerId: 0);
        $headers = $this->deliveryManHeaders(deliveryMan: $deliveryMan) + [IdempotencyKeyMiddleware::HEADER => (string) Str::uuid()];

        $first = $this->postJson(self::WITHDRAW_URI, ['amount' => 50], $headers)->assertCreated();
        $replay = $this->postJson(self::WITHDRAW_URI, ['amount' => 50], $headers)->assertCreated();

        $replay->assertHeader(IdempotencyKeyMiddleware::REPLAY_HEADER, 'true');
        $this->assertSame($first->json(), $replay->json());
        $this->assertSame(1, $this->withdrawCount(deliveryMan: $deliveryMan));
        $this->assertEqualsWithDelta(50, (float) $this->wallet(deliveryMan: $deliveryMan)->pending_withdraw, 0.01);
    }

    public function test_a_key_reused_for_a_different_amount_is_refused(): void
    {
        $deliveryMan = $this->deliveryManWithWallet(sellerId: 0);
        $headers = $this->deliveryManHeaders(deliveryMan: $deliveryMan) + [IdempotencyKeyMiddleware::HEADER => (string) Str::uuid()];

        $this->postJson(self::WITHDRAW_URI, ['amount' => 50], $headers)->assertCreated();

        $this->postJson(self::WITHDRAW_URI, ['amount' => 90], $headers)
            ->assertStatus(422)
            ->assertJsonPath('identical_code', 'idempotency_key_reused_422')
            ->assertJsonPath('content', null)
            ->assertJsonPath('errors.0.error_code', IdempotencyKeyMiddleware::FORM_FIELD);

        $this->assertSame(1, $this->withdrawCount(deliveryMan: $deliveryMan));
    }

    public function test_a_key_is_scoped_to_the_caller(): void
    {
        $firstDeliveryMan = $this->deliveryManWithWallet(sellerId: 0);
        $secondDeliveryMan = $this->deliveryManWithWallet(sellerId: 0);
        $sharedKey = [IdempotencyKeyMiddleware::HEADER => (string) Str::uuid()];

        $this->postJson(self::WITHDRAW_URI, ['amount' => 50], $this->deliveryManHeaders(deliveryMan: $firstDeliveryMan) + $sharedKey)->assertCreated();
        $this->postJson(self::WITHDRAW_URI, ['amount' => 50], $this->deliveryManHeaders(deliveryMan: $secondDeliveryMan) + $sharedKey)
            ->assertCreated()
            ->assertHeaderMissing(IdempotencyKeyMiddleware::REPLAY_HEADER);

        $this->assertSame(1, $this->withdrawCount(deliveryMan: $firstDeliveryMan));
        $this->assertSame(1, $this->withdrawCount(deliveryMan: $secondDeliveryMan));
    }

    public function test_a_refused_first_attempt_can_be_retried_with_the_same_key(): void
    {
        $deliveryMan = $this->deliveryManWithWallet(sellerId: 0, withdrawable: 10);
        $headers = $this->deliveryManHeaders(deliveryMan: $deliveryMan) + [IdempotencyKeyMiddleware::HEADER => (string) Str::uuid()];

        $this->postJson(self::WITHDRAW_URI, ['amount' => 50], $headers)->assertStatus(403);
        DeliverymanWallet::query()->where('delivery_man_id', $deliveryMan->id)->update(['current_balance' => self::CASH_IN_HAND + self::WITHDRAWABLE]);

        $this->postJson(self::WITHDRAW_URI, ['amount' => 50], $headers)->assertCreated()->assertHeaderMissing(IdempotencyKeyMiddleware::REPLAY_HEADER);

        $this->assertSame(1, $this->withdrawCount(deliveryMan: $deliveryMan));
    }

    public function test_a_malformed_key_is_refused_with_the_v6_envelope(): void
    {
        $deliveryMan = $this->deliveryManWithWallet(sellerId: 0);
        $headers = $this->deliveryManHeaders(deliveryMan: $deliveryMan) + [IdempotencyKeyMiddleware::HEADER => 'bad key!'];

        $this->postJson(self::WITHDRAW_URI, ['amount' => 50], $headers)
            ->assertStatus(400)
            ->assertJsonPath('identical_code', 'idempotency_key_invalid_400')
            ->assertJsonStructure(['identical_code', 'message', 'content', 'errors']);

        $this->assertSame(0, $this->withdrawCount(deliveryMan: $deliveryMan));
    }

    public function test_a_vendor_api_cash_collection_retried_with_the_same_key_deducts_once(): void
    {
        $seller = $this->requireFixture(Seller::query()->where('status', 'approved')->orderBy('id')->first(), 'approved seller');
        $deliveryMan = $this->deliveryManHoldingCollectableCash(sellerId: $seller->id);
        $headers = $this->sellerHeaders(seller: $seller) + [IdempotencyKeyMiddleware::HEADER => (string) Str::uuid()];
        $uri = 'api/v6/seller/delivery-men/'.$deliveryMan->id.'/cash-collections';

        $this->postJson($uri, ['amount' => $this->displayAmount(usd: 40)], $headers)->assertSuccessful();
        $this->postJson($uri, ['amount' => $this->displayAmount(usd: 40)], $headers)->assertSuccessful()->assertHeader(IdempotencyKeyMiddleware::REPLAY_HEADER, 'true');

        $this->assertSame(1, $this->cashCollectionCount(deliveryMan: $deliveryMan));
        $this->assertEqualsWithDelta(self::CASH_IN_HAND - 40, (float) $this->wallet(deliveryMan: $deliveryMan)->cash_in_hand, 0.01);
    }

    public function test_an_admin_cash_receive_form_submitted_twice_with_its_token_collects_once(): void
    {
        $deliveryMan = $this->deliveryManHoldingCollectableCash(sellerId: 0);
        $form = ['amount' => $this->displayAmount(usd: 60), IdempotencyKeyMiddleware::FORM_FIELD => (string) Str::uuid()];
        $uri = route('admin.people.delivery-man.cash-receive', ['id' => $deliveryMan->id]);

        $this->actingAs($this->admin(), 'admin')->post($uri, $form)->assertRedirect();
        $this->actingAs($this->admin(), 'admin')->post($uri, $form)->assertRedirect()->assertHeader(IdempotencyKeyMiddleware::REPLAY_HEADER, 'true');

        $this->assertSame(1, $this->cashCollectionCount(deliveryMan: $deliveryMan));
        $this->assertEqualsWithDelta(self::CASH_IN_HAND - 60, (float) $this->wallet(deliveryMan: $deliveryMan)->cash_in_hand, 0.01);
    }

    public function test_an_admin_cash_receive_without_a_token_still_collects_each_time(): void
    {
        $deliveryMan = $this->deliveryManHoldingCollectableCash(sellerId: 0);
        $uri = route('admin.people.delivery-man.cash-receive', ['id' => $deliveryMan->id]);

        $this->actingAs($this->admin(), 'admin')->post($uri, ['amount' => $this->displayAmount(usd: 10)])->assertRedirect();
        $this->actingAs($this->admin(), 'admin')->post($uri, ['amount' => $this->displayAmount(usd: 10)])->assertRedirect();

        $this->assertSame(2, $this->cashCollectionCount(deliveryMan: $deliveryMan));
    }

    public function test_the_admin_cash_receive_form_carries_a_token(): void
    {
        $deliveryMan = $this->deliveryManWithWallet(sellerId: 0);
        $this->applyHttpViewSettings();

        $this->actingAs($this->admin(), 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.people.delivery-man.collect-cash', ['id' => $deliveryMan->id]))
            ->assertOk()
            ->assertSee('name="'.IdempotencyKeyMiddleware::FORM_FIELD.'"', false);
    }

    public function test_every_money_route_carries_the_middleware(): void
    {
        foreach (self::MONEY_ROUTES as $uri) {
            $route = $this->findPostRoute(uri: $uri);

            $this->assertNotNull($route, $uri.' is not registered');
            $this->assertContains('idempotency', $route->gatherMiddleware(), $uri.' has no idempotency middleware');
        }
    }

    public function test_the_low_impact_write_routes_do_not_carry_the_middleware(): void
    {
        foreach (self::LOW_IMPACT_ROUTES as $uri) {
            $route = $this->findPostRoute(uri: $uri);

            $this->assertNotNull($route, $uri.' is not registered');
            $this->assertNotContains('idempotency', $route->gatherMiddleware(), $uri.' should not carry the idempotency middleware');
        }
    }

    private function findPostRoute(string $uri): ?RoutingRoute
    {
        foreach (Route::getRoutes()->get('POST') as $route) {
            if ($route->uri() === $uri) {
                return $route;
            }
        }

        return null;
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
    }

    private function deliveryManWithWallet(int $sellerId, float $withdrawable = self::WITHDRAWABLE): DeliveryMan
    {
        $deliveryMan = new DeliveryMan;
        $deliveryMan->forceFill([
            'seller_id' => $sellerId,
            'f_name' => 'Idempotent',
            'l_name' => 'Rider',
            'phone' => '01'.random_int(100000000, 999999999),
            'email' => 'idempotent-rider-'.Str::lower(Str::random(10)).'@example.test',
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
            'auth_token' => Str::random(50),
        ])->save();

        DeliverymanWallet::query()->create([
            'delivery_man_id' => $deliveryMan->id,
            'cash_in_hand' => self::CASH_IN_HAND,
            'current_balance' => self::CASH_IN_HAND + $withdrawable,
            'pending_withdraw' => 0,
            'total_withdraw' => 0,
        ]);

        return $deliveryMan;
    }

    private function deliveryManHoldingCollectableCash(int $sellerId): DeliveryMan
    {
        $deliveryMan = $this->deliveryManWithWallet(sellerId: $sellerId);

        DeliverymanWallet::query()->where('delivery_man_id', $deliveryMan->id)->update(['current_balance' => 0]);

        return $deliveryMan;
    }

    private function wallet(DeliveryMan $deliveryMan): DeliverymanWallet
    {
        return DeliverymanWallet::query()->where('delivery_man_id', $deliveryMan->id)->firstOrFail();
    }

    private function withdrawCount(DeliveryMan $deliveryMan): int
    {
        return WithdrawRequest::query()->where('delivery_man_id', $deliveryMan->id)->count();
    }

    private function cashCollectionCount(DeliveryMan $deliveryMan): int
    {
        return DeliveryManTransaction::query()->where('delivery_man_id', $deliveryMan->id)->count();
    }

    private function displayAmount(float $usd): float
    {
        $rate = (float) currencyConverter(amount: 1);

        return round($usd * ($rate > 0 ? 1 / $rate : 1), 6);
    }
}
