<?php

namespace Tests\Feature\Auction;

use App\Models\Admin;
use App\Models\Seller;
use App\Models\User;
use App\Utils\RequestMemo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\ItemCondition;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Models\AuctionProduct;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class ListingAmountCurrencyApiTest extends ContractTestCase
{
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    private const USD_RATE_AGAINST_DEFAULT = 3.25;

    private const SECOND_CURRENCY_CODE = 'ALT';

    private const SECOND_CURRENCY_RATE = 2;

    private const SUBMITTED = [
        'starting_price' => 64,
        'minimum_increment_amount' => 8,
        'maximum_decrement_amount' => 4,
        'shipping_fee' => 2,
    ];

    private const STORED_FROM_DEFAULT = [
        'starting_price' => 208,
        'minimum_increment_amount' => 26,
        'maximum_decrement_amount' => 13,
        'shipping_fee' => 6.5,
    ];

    private const STORED_FROM_SECOND_CURRENCY = [
        'starting_price' => 104,
        'minimum_increment_amount' => 13,
        'maximum_decrement_amount' => 6.5,
        'shipping_fee' => 3.25,
    ];

    private const STORED_AMOUNTS = [
        'starting_price' => 100,
        'minimum_increment_amount' => 10,
        'maximum_decrement_amount' => 5,
        'shipping_fee' => 7.5,
    ];

    protected string $apiPrefix = 'api/v6';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Storage::fake('public');
        $this->rememberLanguageFiles();
        $this->putAuctionSetting(type: 'active_auction_for_customer', value: 1);
        $this->pinCurrencies(currencyModel: 'multi_currency');
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public static function currencyCases(): array
    {
        return [
            'no currency code reads the default currency' => [null, self::STORED_FROM_DEFAULT],
            'an active currency code is honoured' => [self::SECOND_CURRENCY_CODE, self::STORED_FROM_SECOND_CURRENCY],
            'a lower-case code is honoured' => [strtolower(self::SECOND_CURRENCY_CODE), self::STORED_FROM_SECOND_CURRENCY],
            'an unknown code falls back to the default currency' => ['XYZ', self::STORED_FROM_DEFAULT],
            'an inactive code falls back to the default currency' => ['OFF', self::STORED_FROM_DEFAULT],
        ];
    }

    #[Test]
    #[DataProvider('currencyCases')]
    public function the_vendor_create_stores_usd_converted_from_the_sent_currency(?string $currencyCode, array $expected): void
    {
        $seller = $this->seedV6Seller();

        $response = $this->multipart('auction/seller/products', [...$this->createPayload(), ...$this->currencyField($currencyCode)], $this->bearer($seller['token']))->assertOk();

        $this->assertStoredAmounts(auction: AuctionProduct::query()->findOrFail($response->json('content.data.id')), expected: $expected);
    }

    #[Test]
    #[DataProvider('currencyCases')]
    public function the_customer_create_stores_usd_converted_from_the_sent_currency(?string $currencyCode, array $expected): void
    {
        $this->actingAsApiCustomer();

        $response = $this->multipart('auction/products', [...$this->createPayload(), ...$this->currencyField($currencyCode)])->assertOk();

        $this->assertStoredAmounts(auction: AuctionProduct::query()->findOrFail($response->json('content.data.id')), expected: $expected);
    }

    #[Test]
    #[DataProvider('currencyCases')]
    public function the_vendor_update_of_an_unlocked_auction_stores_usd_converted_from_the_sent_currency(?string $currencyCode, array $expected): void
    {
        $seller = $this->seedV6Seller();
        $auction = $this->upcomingAuction(owner: ['owner_type' => OwnerType::SELLER, 'owner_id' => $seller['id'], 'shop_id' => $seller['shop_id']]);

        $this->apiPost("auction/seller/products/{$auction->id}", [...$this->updatePayload($auction), ...self::SUBMITTED, ...$this->currencyField($currencyCode)], $this->bearer($seller['token']))->assertOk();

        $this->assertStoredAmounts(auction: $auction->fresh(), expected: $expected);
    }

    #[Test]
    #[DataProvider('currencyCases')]
    public function the_customer_update_of_an_unlocked_auction_stores_usd_converted_from_the_sent_currency(?string $currencyCode, array $expected): void
    {
        $customerId = $this->actingAsApiCustomer();
        $auction = $this->upcomingAuction(owner: ['owner_type' => OwnerType::CUSTOMER, 'owner_id' => $customerId]);

        $this->apiPost("auction/products/{$auction->id}", [...$this->updatePayload($auction), ...self::SUBMITTED, ...$this->currencyField($currencyCode)])->assertOk();

        $this->assertStoredAmounts(auction: $auction->fresh(), expected: $expected);
    }

    #[Test]
    #[DataProvider('currencyCases')]
    public function the_vendor_relaunch_stores_usd_converted_from_the_sent_currency(?string $currencyCode, array $expected): void
    {
        $seller = $this->seedV6Seller();
        $auction = $this->unsoldAuction(owner: ['owner_type' => OwnerType::SELLER, 'owner_id' => $seller['id'], 'shop_id' => $seller['shop_id']]);

        $response = $this->apiPost("auction/seller/products/{$auction->id}/relaunch", [...$this->relaunchPayload($auction), ...$this->currencyField($currencyCode)], $this->bearer($seller['token']))->assertOk();

        $this->assertStoredAmounts(auction: AuctionProduct::query()->findOrFail($response->json('content.data.id')), expected: $expected);
    }

    #[Test]
    #[DataProvider('currencyCases')]
    public function the_customer_relaunch_stores_usd_converted_from_the_sent_currency(?string $currencyCode, array $expected): void
    {
        $customerId = $this->actingAsApiCustomer();
        $auction = $this->unsoldAuction(owner: ['owner_type' => OwnerType::CUSTOMER, 'owner_id' => $customerId]);

        $response = $this->apiPost("auction/products/{$auction->id}/relaunch", [...$this->relaunchPayload($auction), ...$this->currencyField($currencyCode)])->assertOk();

        $this->assertStoredAmounts(auction: AuctionProduct::query()->findOrFail($response->json('content.data.id')), expected: $expected);
    }

    public static function lockedCurrencyCases(): array
    {
        return [
            'the default currency, shown rounded half up' => [null, 1 / self::USD_RATE_AGAINST_DEFAULT],
            'the sent currency, shown rounded half up' => [self::SECOND_CURRENCY_CODE, self::SECOND_CURRENCY_RATE / self::USD_RATE_AGAINST_DEFAULT],
        ];
    }

    #[Test]
    #[DataProvider('lockedCurrencyCases')]
    public function a_vendor_save_of_a_bid_holding_auction_compares_in_the_sent_currency(?string $currencyCode, float $usdToSentRate): void
    {
        $seller = $this->seedV6Seller();
        $auction = $this->bidHoldingAuction(owner: ['owner_type' => OwnerType::SELLER, 'owner_id' => $seller['id'], 'shop_id' => $seller['shop_id']]);
        $shown = array_map(fn (float|int $amount): float => round($amount * $usdToSentRate, 2), self::STORED_AMOUNTS);
        $headers = $this->bearer($seller['token']);

        $this->apiPost("auction/seller/products/{$auction->id}", [...$this->updatePayload($auction), ...$shown, ...$this->currencyField($currencyCode)], $headers)->assertOk();
        $this->assertStoredAmounts(auction: $auction->fresh(), expected: self::STORED_AMOUNTS);

        $refused = $this->apiPost("auction/seller/products/{$auction->id}", [...$this->updatePayload($auction), ...$shown, 'starting_price' => $shown['starting_price'] + 1, ...$this->currencyField($currencyCode)], $headers);

        $refused->assertStatus(409);
        $this->assertSame('auction_edit_locked_409', $refused->json('identical_code'));
        $this->assertStoredAmounts(auction: $auction->fresh(), expected: self::STORED_AMOUNTS);
    }

    #[Test]
    public function a_vendor_save_of_a_bid_holding_auction_with_its_times_sent_in_utc_is_not_refused(): void
    {
        $previousTimezone = date_default_timezone_get();
        config(['app.timezone' => 'Asia/Dhaka']);
        date_default_timezone_set('Asia/Dhaka');
        $seller = $this->seedV6Seller();
        $auction = $this->bidHoldingAuction(owner: ['owner_type' => OwnerType::SELLER, 'owner_id' => $seller['id'], 'shop_id' => $seller['shop_id']]);
        $shown = array_map(fn (float|int $amount): float => round($amount / self::USD_RATE_AGAINST_DEFAULT, 2), self::STORED_AMOUNTS);
        $utc = fn ($time): string => $time->copy()->setTimezone('UTC')->format('Y-m-d\\TH:i:s.v\\Z');

        $this->apiPost("auction/seller/products/{$auction->id}", [
            ...$this->updatePayload($auction),
            ...$shown,
            'auction_start_time' => $utc($auction->start_time),
            'auction_end_time' => $utc($auction->end_time),
        ], $this->bearer($seller['token']))->assertOk();

        $this->assertSame($auction->start_time->format('Y-m-d H:i'), $auction->fresh()->start_time->format('Y-m-d H:i'));
        $this->assertSame($auction->end_time->format('Y-m-d H:i'), $auction->fresh()->end_time->format('Y-m-d H:i'));
        date_default_timezone_set($previousTimezone);
    }

    #[Test]
    public function a_customer_save_of_a_bid_holding_auction_in_another_currency_is_not_compared_with_the_default(): void
    {
        $customerId = $this->actingAsApiCustomer();
        $auction = $this->bidHoldingAuction(owner: ['owner_type' => OwnerType::CUSTOMER, 'owner_id' => $customerId]);
        $shownInDefault = array_map(fn (float|int $amount): float => round($amount / self::USD_RATE_AGAINST_DEFAULT, 2), self::STORED_AMOUNTS);

        $this->apiPost("auction/products/{$auction->id}", [...$this->updatePayload($auction), ...$shownInDefault, 'current_currency_code' => self::SECOND_CURRENCY_CODE])
            ->assertStatus(409);
        $this->apiPost("auction/products/{$auction->id}", [...$this->updatePayload($auction), ...$shownInDefault])
            ->assertOk();
    }

    #[Test]
    public function single_currency_mode_stores_the_amounts_as_sent_whatever_the_code(): void
    {
        $this->pinCurrencies(currencyModel: 'single_currency');
        $seller = $this->seedV6Seller();

        foreach ([null, self::SECOND_CURRENCY_CODE] as $currencyCode) {
            $response = $this->multipart('auction/seller/products', [...$this->createPayload(), ...$this->currencyField($currencyCode)], $this->bearer($seller['token']))->assertOk();

            $this->assertStoredAmounts(auction: AuctionProduct::query()->findOrFail($response->json('content.data.id')), expected: self::SUBMITTED);
        }
    }

    #[Test]
    public function a_panel_create_stores_usd_converted_from_the_default_currency(): void
    {
        $response = $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.auction.products.store'), [...$this->createPayload(), 'current_currency_code' => self::SECOND_CURRENCY_CODE], ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']);

        $response->assertOk();
        $this->assertStoredAmounts(auction: AuctionProduct::query()->where('owner_type', OwnerType::ADMIN)->latest('id')->firstOrFail(), expected: self::STORED_FROM_DEFAULT);
    }

    #[Test]
    public function a_panel_recreate_stores_usd_converted_from_the_default_currency(): void
    {
        $source = $this->unsoldAuction(owner: ['owner_type' => OwnerType::ADMIN, 'owner_id' => 1]);
        $payload = [...$this->createPayload(), 'current_currency_code' => self::SECOND_CURRENCY_CODE];
        unset($payload['thumbnail'], $payload['images']);

        $response = $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.auction.products.recreate.store', ['id' => $source->id]), $payload, ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']);

        $response->assertOk();
        $this->assertStoredAmounts(auction: AuctionProduct::query()->where('owner_type', OwnerType::ADMIN)->latest('id')->firstOrFail(), expected: self::STORED_FROM_DEFAULT);
    }

    #[Test]
    public function a_storefront_save_stores_usd_converted_from_the_default_currency(): void
    {
        $customer = User::query()->findOrFail($this->actingAsApiCustomer());
        $auction = $this->upcomingAuction(owner: ['owner_type' => OwnerType::CUSTOMER, 'owner_id' => $customer->id]);

        $this->actingAs($customer, 'customer')
            ->post(route('auction.auction-update-product.update', ['id' => $auction->id]), [...$this->updatePayload($auction), ...self::SUBMITTED, 'current_currency_code' => self::SECOND_CURRENCY_CODE], ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk();

        $this->assertStoredAmounts(auction: $auction->fresh(), expected: self::STORED_FROM_DEFAULT);
    }

    #[Test]
    public function a_vendor_panel_create_and_update_store_usd_converted_from_the_default_currency(): void
    {
        $seller = Seller::query()->findOrFail($this->seedV6Seller()['id']);
        $headers = ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'];

        $this->actingAs($seller, 'seller')
            ->post(route('vendor.auction.products.store'), [...$this->createPayload(), 'current_currency_code' => self::SECOND_CURRENCY_CODE], $headers)
            ->assertOk();
        $created = AuctionProduct::query()->where('owner_type', OwnerType::SELLER)->where('owner_id', $seller->id)->latest('id')->firstOrFail();
        $this->assertStoredAmounts(auction: $created, expected: self::STORED_FROM_DEFAULT);

        $auction = $this->upcomingAuction(owner: ['owner_type' => OwnerType::SELLER, 'owner_id' => $seller->id]);
        $this->actingAs($seller, 'seller')
            ->post(route('vendor.auction.products.update', ['id' => $auction->id]), [...$this->updatePayload($auction), ...self::SUBMITTED, 'current_currency_code' => self::SECOND_CURRENCY_CODE], $headers)
            ->assertRedirect(route('vendor.auction.products.view', ['id' => $auction->id]));
        $this->assertStoredAmounts(auction: $auction->fresh(), expected: self::STORED_FROM_DEFAULT);
    }

    #[Test]
    public function a_one_minor_unit_api_edit_of_an_unlocked_auction_in_the_sent_currency_is_saved(): void
    {
        $seller = $this->seedV6Seller();
        $auction = $this->upcomingAuction(owner: ['owner_type' => OwnerType::SELLER, 'owner_id' => $seller['id'], 'shop_id' => $seller['shop_id']]);
        $usdToSent = self::SECOND_CURRENCY_RATE / self::USD_RATE_AGAINST_DEFAULT;
        $shown = array_map(fn (float|int $amount): float => round($amount * $usdToSent, 2), self::STORED_AMOUNTS);
        $uri = "auction/seller/products/{$auction->id}";
        $currency = ['current_currency_code' => self::SECOND_CURRENCY_CODE];

        $this->apiPost($uri, [...$this->updatePayload($auction), ...$shown, ...$currency], $this->bearer($seller['token']))->assertOk();
        $this->assertStoredAmounts(auction: $auction->fresh(), expected: self::STORED_AMOUNTS);

        $this->apiPost($uri, [...$this->updatePayload($auction), ...$shown, 'starting_price' => $shown['starting_price'] + 0.01, ...$currency], $this->bearer($seller['token']))->assertOk();
        $this->assertEqualsWithDelta(($shown['starting_price'] + 0.01) / $usdToSent, (float) $auction->fresh()->starting_price, 0.000001);
    }

    #[Test]
    public function the_api_create_converts_correctly_when_rates_are_quoted_against_usd(): void
    {
        DB::table('currencies')->where('code', 'USD')->update(['exchange_rate' => 1]);
        DB::table('currencies')->where('code', 'LRC')->update(['exchange_rate' => 0.5]);
        DB::table('currencies')->where('code', self::SECOND_CURRENCY_CODE)->update(['exchange_rate' => 4]);
        $this->app['cache']->flush();
        RequestMemo::flush();
        $seller = $this->seedV6Seller();

        $fromDefault = $this->multipart('auction/seller/products', $this->createPayload(), $this->bearer($seller['token']))->assertOk();
        $fromSecond = $this->multipart('auction/seller/products', [...$this->createPayload(), 'current_currency_code' => self::SECOND_CURRENCY_CODE], $this->bearer($seller['token']))->assertOk();

        $this->assertStoredAmounts(auction: AuctionProduct::query()->findOrFail($fromDefault->json('content.data.id')), expected: array_map(fn (float|int $amount): float => $amount / 0.5, self::SUBMITTED));
        $this->assertStoredAmounts(auction: AuctionProduct::query()->findOrFail($fromSecond->json('content.data.id')), expected: array_map(fn (float|int $amount): float => $amount / 4, self::SUBMITTED));
    }

    public static function invalidCurrencyCodes(): array
    {
        $cases = [];

        foreach (['vendor', 'customer'] as $actor) {
            foreach (['store', 'update', 'relaunch'] as $action) {
                $cases["{$actor} {$action} with a list"] = [$actor, $action, ['ALT']];
                $cases["{$actor} {$action} with eleven characters"] = [$actor, $action, str_repeat('A', 11)];
            }
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('invalidCurrencyCodes')]
    public function an_invalid_currency_code_is_refused_with_a_translated_message(string $actor, string $action, mixed $currencyCode): void
    {
        $headers = ['lang' => 'en', 'X-localization' => 'en'];

        if ($actor === 'vendor') {
            $seller = $this->seedV6Seller();
            $owner = ['owner_type' => OwnerType::SELLER, 'owner_id' => $seller['id'], 'shop_id' => $seller['shop_id']];
            $headers += $this->bearer($seller['token']);
            $base = 'auction/seller/products';
        } else {
            $owner = ['owner_type' => OwnerType::CUSTOMER, 'owner_id' => $this->actingAsApiCustomer()];
            $base = 'auction/products';
        }

        [$uri, $payload] = match ($action) {
            'store' => [$base, $this->createPayload()],
            'update' => [$base.'/'.($auction = $this->upcomingAuction(owner: $owner))->id, [...$this->updatePayload($auction), ...self::SUBMITTED]],
            'relaunch' => [$base.'/'.($auction = $this->unsoldAuction(owner: $owner))->id.'/relaunch', $this->relaunchPayload($auction)],
        };

        $response = $this->multipart($uri, [...$payload, 'current_currency_code' => $currencyCode], $headers);

        $response->assertStatus(422);
        $this->assertContains(
            ['error_code' => 'current_currency_code', 'message' => 'Please select a valid currency'],
            collect($response->json('errors'))->map(fn (array $error): array => ['error_code' => $error['error_code'], 'message' => $error['message']])->all(),
        );
    }

    private function assertStoredAmounts(AuctionProduct $auction, array $expected): void
    {
        foreach ($expected as $field => $amount) {
            $this->assertEqualsWithDelta((float) $amount, (float) $auction->{$field}, 0.000001, $field);
        }
    }

    private function currencyField(?string $currencyCode): array
    {
        return $currencyCode === null ? [] : ['current_currency_code' => $currencyCode];
    }

    private function multipart(string $uri, array $data, array $headers = []): TestResponse
    {
        return $this->post($this->url($uri), $data, ['Accept' => 'application/json', 'X-localization' => 'en', ...$headers]);
    }

    private function createPayload(): array
    {
        return [
            'lang' => ['en'],
            'name' => ['Currency listing'],
            'description' => ['Currency listing description'],
            'category_id' => $this->category(),
            'item_condition' => ItemCondition::GOOD,
            'product_type' => 'physical',
            ...self::SUBMITTED,
            'auction_start_time' => now()->addDay()->format('Y-m-d H:i:s'),
            'auction_end_time' => now()->addDays(3)->format('Y-m-d H:i:s'),
            'thumbnail' => UploadedFile::fake()->image('thumbnail.png'),
            'images' => [UploadedFile::fake()->image('image.png')],
        ];
    }

    private function updatePayload(AuctionProduct $auction): array
    {
        return [
            'lang' => ['en'],
            'name' => [$auction->getRawOriginal('name')],
            'description' => ['Same description'],
            'category_id' => $auction->category_id,
            'item_condition' => ItemCondition::GOOD,
            'auction_start_time' => $auction->start_time->format('Y-m-d H:i:s'),
            'auction_end_time' => $auction->end_time->format('Y-m-d H:i:s'),
            'existing_images' => ['contract.webp'],
        ];
    }

    private function relaunchPayload(AuctionProduct $auction): array
    {
        return [
            'lang' => ['en'],
            'name' => [$auction->getRawOriginal('name')],
            'category_id' => $auction->category_id,
            'product_type' => 'physical',
            'item_condition' => ItemCondition::GOOD,
            'entry_fee' => 0,
            ...self::SUBMITTED,
            'start_time' => now()->addDay()->format('Y-m-d H:i:s'),
            'end_time' => now()->addDays(3)->format('Y-m-d H:i:s'),
            'status' => 1,
        ];
    }

    private function upcomingAuction(array $owner): AuctionProduct
    {
        return AuctionProduct::query()->findOrFail($this->seedAuction([
            ...$owner,
            ...self::STORED_AMOUNTS,
            'auction_current_status' => AuctionStatus::UPCOMING,
            'start_time' => now()->addDay()->startOfMinute(),
            'end_time' => now()->addDays(3)->startOfMinute(),
        ])->id);
    }

    private function unsoldAuction(array $owner): AuctionProduct
    {
        return AuctionProduct::query()->findOrFail($this->seedAuction([
            ...$owner,
            ...self::STORED_AMOUNTS,
            'auction_current_status' => AuctionStatus::UNSOLD,
            'start_time' => now()->subDays(3),
            'end_time' => now()->subDays(2),
        ])->id);
    }

    private function bidHoldingAuction(array $owner): AuctionProduct
    {
        $auction = AuctionProduct::query()->findOrFail($this->seedAuction([
            ...$owner,
            ...self::STORED_AMOUNTS,
            'start_time' => now()->subHour()->startOfMinute(),
            'end_time' => now()->addDay()->startOfMinute(),
        ])->id);

        DB::table('auction_bids')->insert([
            'auction_product_id' => $auction->id,
            'user_id' => 930001,
            'bid_amount' => 110,
            'is_withdraw_bid' => 0,
            'bid_time' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $auction;
    }

    private function category(): int
    {
        return $this->seedAuction()->category_id;
    }

    private function admin(): Admin
    {
        return Admin::query()->where('admin_role_id', 1)->orderBy('id')->firstOrFail();
    }

    private function pinCurrencies(string $currencyModel): void
    {
        DB::table('currencies')->updateOrInsert(['code' => 'USD'], ['name' => 'USD', 'symbol' => '$', 'exchange_rate' => self::USD_RATE_AGAINST_DEFAULT, 'status' => 1]);
        DB::table('currencies')->whereIn('code', ['LRC', self::SECOND_CURRENCY_CODE, 'OFF'])->delete();
        $defaultId = DB::table('currencies')->insertGetId(['name' => 'Listing rate', 'symbol' => 'LR', 'code' => 'LRC', 'exchange_rate' => 1, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('currencies')->insert([
            ['name' => 'Alternate', 'symbol' => 'AL', 'code' => self::SECOND_CURRENCY_CODE, 'exchange_rate' => self::SECOND_CURRENCY_RATE, 'status' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Inactive', 'symbol' => 'OF', 'code' => 'OFF', 'exchange_rate' => 5, 'status' => 0, 'created_at' => now(), 'updated_at' => now()],
        ]);

        foreach (['currency_model' => $currencyModel, 'system_default_currency' => $defaultId, 'decimal_point_settings' => 2] as $type => $value) {
            DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => $value]);
        }

        forgetWebConfig();
        $this->app['cache']->flush();
        RequestMemo::flush();
        session()->forget(['default', 'usd', 'system_default_currency_info', 'currency_code', 'currency_symbol', 'currency_exchange_rate']);
    }
}
