<?php

namespace Tests\Feature\Wallet;

use App\Events\AddFundToWalletEvent;
use App\Models\Admin;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class AdminAddFundMailTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const AMOUNT = 10;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        DB::table('business_settings')->updateOrInsert(['type' => 'wallet_status'], ['value' => 1]);
    }

    public function test_adding_fund_to_an_email_less_customer_credits_the_wallet_without_dispatching_the_mail_event(): void
    {
        Event::fake([AddFundToWalletEvent::class]);
        $customer = $this->customer(email: null);
        $balanceBefore = (float) $customer->wallet_balance;

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.people.customer.wallet.add-fund'), ['customer_id' => $customer->id, 'amount' => self::AMOUNT, 'reference' => 'test fund'])
            ->assertOk()
            ->assertJsonMissingPath('errors');

        Event::assertNotDispatched(AddFundToWalletEvent::class);
        $this->assertGreaterThan($balanceBefore, (float) $customer->fresh()->wallet_balance);
    }

    public function test_adding_fund_to_a_customer_with_an_email_dispatches_the_mail_event(): void
    {
        Event::fake([AddFundToWalletEvent::class]);
        $customer = $this->customer(email: 'add-fund-test@example.com');

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.people.customer.wallet.add-fund'), ['customer_id' => $customer->id, 'amount' => self::AMOUNT, 'reference' => 'test fund'])
            ->assertOk();

        Event::assertDispatched(AddFundToWalletEvent::class, fn (AddFundToWalletEvent $event): bool => $event->email === 'add-fund-test@example.com');
    }

    private function customer(?string $email): User
    {
        $customer = $this->requireFixture(User::query()->where('id', '>', 0)->where('is_active', 1)->orderBy('id')->first(), 'active customer');
        $customer->forceFill(['email' => $email])->save();

        return $customer;
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }
}
