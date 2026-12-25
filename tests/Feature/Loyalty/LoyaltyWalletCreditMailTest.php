<?php

namespace Tests\Feature\Loyalty;

use App\Events\AddFundToWalletEvent;
use App\Listeners\AddFundToWalletListener;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Utils\RequestMemo;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class LoyaltyWalletCreditMailTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const POINTS_TO_CONVERT = 100;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_conversion_dispatches_the_queued_event_once_and_sends_no_mail_in_the_request(): void
    {
        Event::fake([AddFundToWalletEvent::class]);
        Mail::fake();
        $customer = $this->customerWithPoints();
        $balanceBefore = (float) $customer->wallet_balance;
        $this->enableLoyaltyConversion();

        $this->actingAs($customer, 'customer')->post(route('loyalty-exchange-currency'), ['point' => self::POINTS_TO_CONVERT]);

        Event::assertDispatchedTimes(AddFundToWalletEvent::class, 1);
        Event::assertDispatched(AddFundToWalletEvent::class, fn (AddFundToWalletEvent $event): bool => $event->email === $customer->email
            && $event->data['walletTransaction'] instanceof WalletTransaction
            && $event->data['userType'] === 'customer'
            && $event->data['templateName'] === 'add-fund-to-wallet');
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        $this->assertGreaterThan($balanceBefore, (float) $customer->fresh()->wallet_balance);
        $this->assertSame(0, (int) $customer->fresh()->loyalty_point);
    }

    public function test_a_customer_without_an_email_is_credited_and_no_mail_event_is_dispatched(): void
    {
        Event::fake([AddFundToWalletEvent::class]);
        $customer = $this->customerWithPoints();
        $customer->forceFill(['email' => null])->save();
        $balanceBefore = (float) $customer->wallet_balance;
        $this->enableLoyaltyConversion();

        $this->actingAs($customer, 'customer')->post(route('loyalty-exchange-currency'), ['point' => self::POINTS_TO_CONVERT]);

        Event::assertNotDispatched(AddFundToWalletEvent::class);
        $this->assertGreaterThan($balanceBefore, (float) $customer->fresh()->wallet_balance);
        $this->assertSame(0, (int) $customer->fresh()->loyalty_point);
    }

    public function test_the_listener_that_sends_the_mail_is_queued(): void
    {
        $this->assertTrue(is_subclass_of(AddFundToWalletListener::class, ShouldQueue::class));
    }

    private function customerWithPoints(): User
    {
        $customer = $this->requireFixture(User::query()->where('id', '>', 0)->where('is_active', 1)->orderBy('id')->first(), 'active customer');
        $customer->forceFill(['loyalty_point' => self::POINTS_TO_CONVERT, 'email' => $customer->email ?: 'loyalty-test@example.com'])->save();

        return $customer;
    }

    private function enableLoyaltyConversion(): void
    {
        RequestMemo::forget(key: 'web-config:value:wallet_status');
        RequestMemo::remember(key: 'web-config:value:wallet_status', resolver: fn () => 1);
        RequestMemo::forget(key: 'web-config:value:loyalty_point_status');
        RequestMemo::remember(key: 'web-config:value:loyalty_point_status', resolver: fn () => 1);
        RequestMemo::forget(key: 'web-config:value:loyalty_point_exchange_rate');
        RequestMemo::remember(key: 'web-config:value:loyalty_point_exchange_rate', resolver: fn () => 1);
        RequestMemo::forget(key: 'web-config:value:loyalty_point_minimum_point');
        RequestMemo::remember(key: 'web-config:value:loyalty_point_minimum_point', resolver: fn () => 1);
    }
}
