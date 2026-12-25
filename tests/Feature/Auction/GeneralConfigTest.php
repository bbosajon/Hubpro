<?php

namespace Tests\Feature\Auction;

use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as EntryFeeValidator;
use Modules\Auction\app\Http\Requests\Admin\Config\UpdateRequest;
use Modules\Auction\app\Services\New\BusinessSettingService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\ContractTestCase;

class GeneralConfigTest extends ContractTestCase
{
    use RequiresAuctionAddon;

    private const DEFAULT_CURRENCY_EXCHANGE_RATE = 84;

    protected function setUp(): void
    {
        parent::setUp();

        $defaultCurrencyId = DB::table('currencies')->insertGetId([
            'name' => 'Entry fee test currency',
            'symbol' => 'T',
            'code' => 'TST',
            'exchange_rate' => self::DEFAULT_CURRENCY_EXCHANGE_RATE,
            'status' => 1,
        ]);

        $this->useSetting(type: 'currency_model', value: MULTI_CURRENCY);
        $this->useSetting(type: 'system_default_currency', value: $defaultCurrencyId);
    }

    #[Test]
    public function the_entry_fee_percentage_is_stored_as_entered_under_multi_currency(): void
    {
        $this->saveGeneralConfig(entryFeePercentage: 2);

        $this->assertSame(2.0, (float) getWebConfig(name: 'auction_entry_fee_amount_value'));
        $this->assertSame(4.0, getAuctionEntryFeeByStartingPrice(price: 200));
    }

    #[Test]
    public function saving_the_page_again_keeps_the_entry_fee_percentage(): void
    {
        $this->saveGeneralConfig(entryFeePercentage: 2);
        $this->saveGeneralConfig(entryFeePercentage: (float) getWebConfig(name: 'auction_entry_fee_amount_value'));

        $this->assertSame(2.0, (float) getWebConfig(name: 'auction_entry_fee_amount_value'));
    }

    #[Test]
    public function the_entry_fee_percentage_must_be_between_0_and_100(): void
    {
        $this->assertTrue($this->entryFeeValidator(entryFeePercentage: 100)->passes());
        $this->assertTrue($this->entryFeeValidator(entryFeePercentage: 101)->fails());
        $this->assertTrue($this->entryFeeValidator(entryFeePercentage: -1)->fails());
    }

    private function saveGeneralConfig(float $entryFeePercentage): void
    {
        app(BusinessSettingService::class)->updateGeneralConfig(data: [
            'auction_feature_status' => 1,
            'auction_entry_fee_amount_status' => 1,
            'auction_entry_fee_amount_value' => $entryFeePercentage,
        ]);

        AppCache::forgetAll();
        RequestMemo::flush();
        forgetWebConfig();
    }

    private function entryFeeValidator(float $entryFeePercentage): EntryFeeValidator
    {
        $request = UpdateRequest::create(uri: '/', method: 'POST', parameters: [
            'auction_entry_fee_amount_status' => 1,
            'auction_entry_fee_amount_value' => $entryFeePercentage,
        ]);

        return Validator::make($request->all(), $request->rules(), $request->messages());
    }

    private function useSetting(string $type, mixed $value): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => $value]);
        AppCache::forgetAll();
        RequestMemo::flush();
        forgetWebConfig();
    }
}
