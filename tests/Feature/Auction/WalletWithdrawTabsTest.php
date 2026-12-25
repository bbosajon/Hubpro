<?php

namespace Tests\Feature\Auction;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\WithdrawStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\ContractTestCase;

class WalletWithdrawTabsTest extends ContractTestCase
{
    use AppliesHttpViewSettings;
    use RequiresAuctionAddon;

    private const NOTES = [
        WithdrawStatus::PENDING => 'tab-note-pending',
        WithdrawStatus::APPROVED => 'tab-note-approved',
        WithdrawStatus::DENIED_STATUS => 'tab-note-denied',
        WithdrawStatus::REJECTED => 'tab-note-rejected',
    ];

    public static function themes(): array
    {
        return [['default'], ['theme_aster']];
    }

    #[Test]
    #[DataProvider('themes')]
    public function each_withdraw_tab_lists_only_the_requests_of_its_status(string $theme): void
    {
        config(['app.theme' => $theme]);
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        $this->applyHttpViewSettings();
        $customer = $this->customerWithWithdrawOfEveryStatus();

        $this->assertTabShows(customer: $customer, tab: null, visible: array_values(self::NOTES));
        $this->assertTabShows(customer: $customer, tab: 'all', visible: array_values(self::NOTES));
        $this->assertTabShows(customer: $customer, tab: WithdrawStatus::PENDING, visible: [self::NOTES[WithdrawStatus::PENDING]]);
        $this->assertTabShows(customer: $customer, tab: WithdrawStatus::APPROVED, visible: [self::NOTES[WithdrawStatus::APPROVED]]);
        $this->assertTabShows(customer: $customer, tab: WithdrawStatus::DENIED_STATUS, visible: [self::NOTES[WithdrawStatus::DENIED_STATUS], self::NOTES[WithdrawStatus::REJECTED]]);
        $this->assertTabShows(customer: $customer, tab: 'unknown', visible: array_values(self::NOTES));
    }

    private function assertTabShows(User $customer, ?string $tab, array $visible): void
    {
        $response = $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('auction.wallet.index', array_filter(['withdraw_status' => $tab])))
            ->assertOk()
            ->assertSee('All Request')
            ->assertSee('withdraw_status=approved', false);

        foreach (self::NOTES as $note) {
            in_array($note, $visible, true) ? $response->assertSee($note) : $response->assertDontSee($note);
        }
    }

    private function customerWithWithdrawOfEveryStatus(): User
    {
        $customer = User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Withdraw Tab Customer',
            'f_name' => 'Withdraw',
            'l_name' => 'Tab',
            'email' => 'auction.withdraw.tabs.'.uniqid().'@example.test',
            'phone' => '+1700'.random_int(1000000, 9999999),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]));

        foreach (self::NOTES as $status => $note) {
            DB::table('auction_withdraws')->insert([
                'owner_type' => OwnerType::CUSTOMER,
                'owner_id' => $customer->id,
                'auction_product_id' => null,
                'amount' => 10,
                'commission_amount' => 0,
                'transaction_note' => $note,
                'request_time' => now(),
                'status' => $status,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $customer;
    }
}
