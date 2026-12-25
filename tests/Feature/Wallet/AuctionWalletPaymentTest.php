<?php

namespace Tests\Feature\Wallet;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\EntryFee\EntryFeeService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class AuctionWalletPaymentTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_an_entry_fee_is_not_marked_paid_when_the_wallet_is_turned_off(): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => 'wallet_status'], ['value' => 0]);
        $customer = User::query()->findOrFail(DB::table('users')->insertGetId([
            'f_name' => 'Wallet', 'l_name' => 'Test', 'email' => 'wallet-off@example.test', 'phone' => '+8801990081000',
            'password' => bcrypt('unused'), 'wallet_balance' => 500, 'created_at' => now(), 'updated_at' => now(),
        ]));
        $auction = (new AuctionProduct)->forceFill(['id' => 990081]);

        $outcome = app(EntryFeeService::class)->debitWallet(auction: $auction, customer: $customer, feeAmount: 20);

        $this->assertSame(EntryFeeService::REASON_WALLET_PAYMENT_FAILED, $outcome);
        $this->assertSame(500.0, (float) $customer->fresh()->wallet_balance);
        $this->assertFalse(DB::table('auction_participants')->where(['auction_product_id' => 990081, 'user_id' => $customer->id])->exists());
    }
}
