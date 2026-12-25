<?php

namespace Tests\Feature\Auction;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\User;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

class ParticipantWalletRefusalMessageTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class, ThrottleRequests::class]);
        $this->putAuctionSetting(type: 'auction_entry_fee_amount_status', value: 1);
        $this->putAuctionSetting(type: 'auction_entry_fee_amount_value', value: 10);
        RequestMemo::flush();
    }

    #[Test]
    public function a_wallet_that_is_turned_off_is_not_reported_as_a_low_balance(): void
    {
        $this->putAuctionSetting(type: 'wallet_status', value: 0);
        RequestMemo::flush();

        $this->payFromWallet(customer: $this->customer(walletBalance: 1000))
            ->assertJson(['status' => 0, 'message' => 'The wallet payment could not be completed. Make sure the wallet is turned on and try again']);
    }

    #[Test]
    public function a_low_balance_is_still_reported_as_a_low_balance(): void
    {
        $this->payFromWallet(customer: $this->customer(walletBalance: 0))
            ->assertJson(['status' => 0, 'message' => 'Your wallet balance is not enough for this payment']);
    }

    private function payFromWallet(User $customer): TestResponse
    {
        return $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->postJson(route('auction.participate.payment'), [
                'auction_product_id' => $this->seedAuction()->id,
                'payment_method' => 'wallet',
            ])
            ->assertOk();
    }

    private function customer(float $walletBalance): User
    {
        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Auction Wallet',
            'f_name' => 'Auction',
            'l_name' => 'Wallet',
            'email' => 'auction-wallet-'.Str::lower(Str::random(10)).'@example.test',
            'phone' => '+1700952'.random_int(1000, 9999),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'wallet_balance' => $walletBalance,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }
}
