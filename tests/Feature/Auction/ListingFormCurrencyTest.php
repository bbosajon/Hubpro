<?php

namespace Tests\Feature\Auction;

use App\Models\Admin;
use App\Models\Seller;
use App\Models\User;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\ProductService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

class ListingFormCurrencyTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const USD_RATE_AGAINST_DEFAULT = 3.25;

    private const AMOUNT_FIELDS = ['starting_price', 'minimum_increment_amount', 'maximum_decrement_amount', 'shipping_fee'];

    private const RECREATE_AMOUNT_FIELDS = ['starting_price', 'minimum_increment_amount', 'maximum_decrement_amount'];

    private const STORED_AMOUNTS = [
        'starting_price' => 100,
        'minimum_increment_amount' => 10,
        'maximum_decrement_amount' => 5,
        'shipping_fee' => 7.5,
    ];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->applyHttpViewSettings();
        $this->pinMultiCurrency(defaultCurrencyRate: 1, usdRate: self::USD_RATE_AGAINST_DEFAULT);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public static function panels(): array
    {
        return [
            'admin' => ['admin'],
            'vendor' => ['vendor'],
        ];
    }

    #[DataProvider('panels')]
    public function test_the_edit_form_shows_every_stored_amount_in_the_default_currency(string $panel): void
    {
        $auction = $this->bidHoldingLiveAuction(owner: $this->ownerFor(panel: $panel));

        $submitted = $this->formAmounts(response: $this->editForm(panel: $panel, auctionId: $auction->id), fields: self::AMOUNT_FIELDS);

        foreach (self::AMOUNT_FIELDS as $field) {
            $this->assertEqualsWithDelta(usdToDefaultCurrency(amount: (float) $auction->{$field}), $submitted[$field], 0.000001, $field);
            $this->assertNotEqualsWithDelta((float) $auction->{$field}, $submitted[$field], 0.01, "{$field} is still shown in USD");
        }
    }

    #[DataProvider('panels')]
    public function test_saving_the_edit_form_unchanged_on_a_bid_holding_auction_is_not_a_price_change(string $panel): void
    {
        $auction = $this->bidHoldingLiveAuction(owner: $this->ownerFor(panel: $panel));
        $submitted = $this->formAmounts(response: $this->editForm(panel: $panel, auctionId: $auction->id), fields: self::AMOUNT_FIELDS);

        $outcome = $this->update(auction: $auction, changes: $submitted);

        $this->assertNotSame(ProductService::REASON_EDIT_LOCKED, $outcome);
        $this->assertStoredAmountsUnchanged(auction: $auction);
    }

    #[DataProvider('panels')]
    public function test_a_real_change_to_a_locked_amount_is_still_refused(string $panel): void
    {
        foreach (['starting_price', 'minimum_increment_amount', 'shipping_fee'] as $field) {
            $auction = $this->bidHoldingLiveAuction(owner: $this->ownerFor(panel: $panel));
            $submitted = $this->formAmounts(response: $this->editForm(panel: $panel, auctionId: $auction->id), fields: self::AMOUNT_FIELDS);
            $submitted[$field] += 1;

            $this->assertSame(ProductService::REASON_EDIT_LOCKED, $this->update(auction: $auction, changes: $submitted), $field);
            $this->assertStoredAmountsUnchanged(auction: $auction);
        }
    }

    public static function decimalPlaces(): array
    {
        return [
            'no decimals' => [0, 31.0],
            'two decimals' => [2, 30.77],
            'three decimals' => [3, 30.769],
        ];
    }

    #[DataProvider('decimalPlaces')]
    public function test_one_minor_unit_off_the_shown_price_is_unchanged_and_two_are_refused(int $decimals, float $expectedShownPrice): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => 'decimal_point_settings'], ['value' => $decimals]);
        forgetWebConfig();
        $minorUnit = 10 ** -$decimals;
        $auction = $this->bidHoldingLiveAuction(owner: $this->ownerFor(panel: 'admin'));
        $shown = $this->formAmounts(response: $this->editForm(panel: 'admin', auctionId: $auction->id), fields: self::AMOUNT_FIELDS);

        $this->assertEqualsWithDelta($expectedShownPrice, $shown['starting_price'], 0.000001);

        foreach ([1, -1] as $direction) {
            $oneUnitOff = [...$shown, 'starting_price' => round($shown['starting_price'] + $direction * $minorUnit, $decimals)];

            $this->assertNotSame(ProductService::REASON_EDIT_LOCKED, $this->update(auction: $auction, changes: $oneUnitOff), "one minor unit {$direction}");
            $this->assertStoredAmountsUnchanged(auction: $auction);
        }

        foreach ([2, -2] as $units) {
            $twoUnitsOff = [...$shown, 'starting_price' => round($shown['starting_price'] + $units * $minorUnit, $decimals)];

            $this->assertSame(ProductService::REASON_EDIT_LOCKED, $this->update(auction: $auction, changes: $twoUnitsOff), "{$units} minor units");
        }
    }

    public static function unlockedMinorUnitEdits(): array
    {
        return [
            'no decimals' => [0, 32.0, 104.0],
            'two decimals' => [2, 30.78, 100.035],
        ];
    }

    #[DataProvider('unlockedMinorUnitEdits')]
    public function test_a_one_minor_unit_edit_of_an_unlocked_auction_is_saved(int $decimals, float $editedPrice, float $expectedStoredPrice): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => 'decimal_point_settings'], ['value' => $decimals]);
        forgetWebConfig();
        $auction = AuctionProduct::query()->findOrFail($this->seedAuction([
            ...self::STORED_AMOUNTS,
            'auction_current_status' => AuctionStatus::UPCOMING,
            'start_time' => now()->addDay(),
            'end_time' => now()->addDays(3),
        ])->id);
        $shown = $this->formAmounts(response: $this->editForm(panel: 'admin', auctionId: $auction->id), fields: self::AMOUNT_FIELDS);

        $this->assertNotSame(ProductService::REASON_EDIT_LOCKED, $this->update(auction: $auction, changes: $shown));
        $this->assertStoredAmountsUnchanged(auction: $auction);

        $this->update(auction: $auction->fresh(), changes: [...$shown, 'starting_price' => $editedPrice]);

        $this->assertEqualsWithDelta($expectedStoredPrice, (float) $auction->fresh()->starting_price, 0.000001);
        $this->assertSame((float) self::STORED_AMOUNTS['minimum_increment_amount'], (float) $auction->fresh()->minimum_increment_amount);
    }

    public function test_a_stale_session_rate_does_not_turn_an_unchanged_save_into_a_price_change(): void
    {
        $auction = $this->bidHoldingLiveAuction(owner: $this->ownerFor(panel: 'admin'));
        $shown = $this->formAmounts(response: $this->editForm(panel: 'admin', auctionId: $auction->id), fields: self::AMOUNT_FIELDS);

        DB::table('currencies')->where('code', 'USD')->update(['exchange_rate' => self::USD_RATE_AGAINST_DEFAULT * 1.5]);
        $this->app['cache']->flush();
        RequestMemo::flush();

        $this->assertNotSame(ProductService::REASON_EDIT_LOCKED, $this->update(auction: $auction, changes: $shown));
        $this->assertStoredAmountsUnchanged(auction: $auction);
    }

    public function test_an_unlocked_save_of_the_shown_amounts_keeps_the_stored_usd_values(): void
    {
        $auction = AuctionProduct::query()->findOrFail($this->seedAuction([
            ...self::STORED_AMOUNTS,
            'auction_current_status' => AuctionStatus::UPCOMING,
            'start_time' => now()->addDay(),
            'end_time' => now()->addDays(3),
        ])->id);
        $shown = $this->formAmounts(response: $this->editForm(panel: 'admin', auctionId: $auction->id), fields: self::AMOUNT_FIELDS);

        $this->assertNotSame(ProductService::REASON_EDIT_LOCKED, $this->update(auction: $auction, changes: $shown));

        $this->assertStoredAmountsUnchanged(auction: $auction);
    }

    public function test_an_unlocked_save_stores_a_changed_amount_converted_from_the_default_currency(): void
    {
        $auction = AuctionProduct::query()->findOrFail($this->seedAuction([
            ...self::STORED_AMOUNTS,
            'auction_current_status' => AuctionStatus::UPCOMING,
            'start_time' => now()->addDay(),
            'end_time' => now()->addDays(3),
        ])->id);
        $shown = $this->formAmounts(response: $this->editForm(panel: 'admin', auctionId: $auction->id), fields: self::AMOUNT_FIELDS);

        $this->update(auction: $auction, changes: [...$shown, 'starting_price' => 64, 'maximum_decrement_amount' => 4]);

        $saved = $auction->fresh();
        $this->assertEqualsWithDelta(208.0, (float) $saved->starting_price, 0.000001);
        $this->assertEqualsWithDelta(13.0, (float) $saved->maximum_decrement_amount, 0.000001);
        $this->assertSame((float) self::STORED_AMOUNTS['minimum_increment_amount'], (float) $saved->minimum_increment_amount);
    }

    public function test_a_blank_maximum_decrement_is_shown_blank_and_saved_as_no_limit(): void
    {
        $auction = AuctionProduct::query()->findOrFail($this->seedAuction([
            ...self::STORED_AMOUNTS,
            'auction_current_status' => AuctionStatus::UPCOMING,
            'start_time' => now()->addDay(),
            'end_time' => now()->addDays(3),
        ])->id);
        $shown = $this->formAmounts(response: $this->editForm(panel: 'admin', auctionId: $auction->id), fields: self::AMOUNT_FIELDS);

        $this->update(auction: $auction, changes: [...$shown, 'maximum_decrement_amount' => '']);
        $editForm = $this->editForm(panel: 'admin', auctionId: $auction->id)->assertOk()->getContent();
        preg_match('/<input\b[^>]*\bname="maximum_decrement_amount"[^>]*>/s', $editForm, $decrementInput);

        $this->assertNull($auction->fresh()->maximum_decrement_amount);
        $this->assertMatchesRegularExpression('/\bvalue=""/', $decrementInput[0]);
        $this->assertStringNotContainsString('required', $decrementInput[0]);
        $this->assertTrue($auction->fresh()->allowsBidRollback());
    }

    public function test_an_unchanged_save_is_not_a_price_change_when_rates_are_quoted_against_usd(): void
    {
        $this->pinMultiCurrency(defaultCurrencyRate: 1 / self::USD_RATE_AGAINST_DEFAULT, usdRate: 1);
        $auction = $this->bidHoldingLiveAuction(owner: $this->ownerFor(panel: 'admin'));
        $shown = $this->formAmounts(response: $this->editForm(panel: 'admin', auctionId: $auction->id), fields: self::AMOUNT_FIELDS);

        $this->assertEqualsWithDelta(30.77, $shown['starting_price'], 0.000001);
        $this->assertNotSame(ProductService::REASON_EDIT_LOCKED, $this->update(auction: $auction, changes: $shown));
        $this->assertStoredAmountsUnchanged(auction: $auction);

        $this->assertSame(ProductService::REASON_EDIT_LOCKED, $this->update(auction: $auction, changes: [...$shown, 'starting_price' => 31]));
    }

    #[DataProvider('panels')]
    public function test_the_recreate_form_shows_the_source_amounts_in_the_default_currency(string $panel): void
    {
        $owner = $this->ownerFor(panel: $panel);
        $auctionId = $this->seedAuction([...$owner, ...self::STORED_AMOUNTS, ...$this->endedAuction()])->id;

        $route = $panel === 'admin' ? 'admin.auction.products.recreate' : 'vendor.auction.products.recreate';
        $shown = $this->formAmounts(response: $this->asPanel(panel: $panel)->get(route($route, ['id' => $auctionId])), fields: self::RECREATE_AMOUNT_FIELDS);

        foreach (self::RECREATE_AMOUNT_FIELDS as $field) {
            $this->assertEqualsWithDelta(usdToDefaultCurrency(amount: (float) self::STORED_AMOUNTS[$field]), $shown[$field], 0.000001, $field);
        }
    }

    public static function themes(): array
    {
        return [
            'default' => ['default'],
            'theme_aster' => ['theme_aster'],
        ];
    }

    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    public function test_the_storefront_listing_forms_show_the_stored_amounts_in_the_default_currency(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        $customer = $this->customer();
        $customerOwned = ['owner_type' => OwnerType::CUSTOMER, 'owner_id' => $customer->id, ...self::STORED_AMOUNTS];

        $forms = [
            [route('auction.auction-update-product', ['id' => $this->seedAuction([...$customerOwned, 'auction_current_status' => AuctionStatus::UPCOMING, 'start_time' => now()->addDay(), 'end_time' => now()->addDays(3)])->id]), self::AMOUNT_FIELDS],
            [route('auction.auction-recreate-product', ['id' => $this->seedAuction([...$customerOwned, ...$this->endedAuction()])->id]), self::AMOUNT_FIELDS],
        ];

        foreach ($forms as [$url, $fields]) {
            $shown = $this->formAmounts(response: $this->actingAs($customer, 'customer')->get($url), fields: $fields);

            foreach ($fields as $field) {
                $this->assertEqualsWithDelta(usdToDefaultCurrency(amount: (float) self::STORED_AMOUNTS[$field]), $shown[$field], 0.000001, "{$url} {$field}");
            }
        }
    }

    private function bidHoldingLiveAuction(array $owner): AuctionProduct
    {
        $auction = AuctionProduct::query()->findOrFail($this->seedAuction([...$owner, ...self::STORED_AMOUNTS])->id);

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

    private function assertStoredAmountsUnchanged(AuctionProduct $auction): void
    {
        $fresh = $auction->fresh();

        foreach (self::AMOUNT_FIELDS as $field) {
            $this->assertSame((float) self::STORED_AMOUNTS[$field], (float) $fresh->{$field}, $field);
        }
    }

    private function update(AuctionProduct $auction, array $changes): mixed
    {
        $payload = array_merge([
            'lang' => ['en'],
            'name' => [$auction->getRawOriginal('name')],
            'description' => ['Same description'],
            'category_id' => $auction->category_id,
            'auction_start_time' => $auction->start_time->format('Y-m-d H:i:s'),
            'auction_end_time' => $auction->end_time->format('Y-m-d H:i:s'),
        ], $changes);

        return app(ProductService::class)->update(
            request: FormRequest::create('/', 'POST', $payload),
            product: $auction,
            approvalStatus: ApprovalStatus::APPROVED,
        );
    }

    private function formAmounts(TestResponse $response, array $fields): array
    {
        $html = $response->assertOk()->getContent();
        $amounts = [];

        foreach ($fields as $field) {
            $this->assertMatchesRegularExpression('/<input\b[^>]*\bname="'.$field.'"[^>]*>/s', $html, "the {$field} input is missing");
            preg_match('/<input\b[^>]*\bname="'.$field.'"[^>]*>/s', $html, $input);
            preg_match('/\bvalue="([^"]*)"/', $input[0], $value);

            $amounts[$field] = (float) ($value[1] ?? 0);
        }

        return $amounts;
    }

    private function editForm(string $panel, int $auctionId): TestResponse
    {
        $route = $panel === 'admin' ? 'admin.auction.products.edit' : 'vendor.auction.products.edit';

        return $this->asPanel(panel: $panel)->get(route($route, ['id' => $auctionId]));
    }

    private function asPanel(string $panel): self
    {
        return $panel === 'admin'
            ? $this->actingAs(Admin::query()->where('admin_role_id', 1)->orderBy('id')->firstOrFail(), 'admin')
            : $this->actingAs($this->vendor(), 'seller');
    }

    private function ownerFor(string $panel): array
    {
        return $panel === 'admin'
            ? ['owner_type' => OwnerType::ADMIN, 'owner_id' => 1]
            : ['owner_type' => OwnerType::SELLER, 'owner_id' => $this->vendor()->id];
    }

    private function endedAuction(): array
    {
        return [
            'start_time' => now()->subDays(3),
            'end_time' => now()->subDays(2),
            'auction_current_status' => AuctionStatus::UNSOLD,
        ];
    }

    private function vendor(): Seller
    {
        return Seller::query()->where('status', 'approved')->orderBy('id')->firstOrFail();
    }

    private function customer(): User
    {
        return $this->requireFixture(User::query()->where('id', '>', 0)->where('is_active', 1)->orderBy('id')->first(), 'active customer');
    }

    private function bootTheme(string $theme): void
    {
        $themePath = base_path('resources/themes/'.$theme);

        config(['app.theme' => $theme]);

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    private function pinMultiCurrency(float $defaultCurrencyRate, float $usdRate): void
    {
        DB::table('currencies')->updateOrInsert(['code' => 'USD'], ['name' => 'USD', 'symbol' => '$', 'exchange_rate' => $usdRate, 'status' => 1]);
        DB::table('currencies')->where('code', 'LRC')->delete();
        $currencyId = DB::table('currencies')->insertGetId(['name' => 'Listing rate', 'symbol' => 'LR', 'code' => 'LRC', 'exchange_rate' => $defaultCurrencyRate, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);

        foreach (['currency_model' => 'multi_currency', 'system_default_currency' => $currencyId, 'decimal_point_settings' => 2] as $type => $value) {
            DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => $value]);
        }

        forgetWebConfig();
        $this->app['cache']->flush();
        RequestMemo::flush();
        session()->forget(['default', 'usd', 'system_default_currency_info', 'currency_code', 'currency_symbol', 'currency_exchange_rate']);
    }
}
