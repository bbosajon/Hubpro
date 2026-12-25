<?php

namespace Tests\Feature\Queue;

use App\Http\Controllers\Admin\Customer\CustomerWalletController;
use App\Http\Controllers\Admin\Settings\ThemeController;
use App\Http\Requests\Admin\Wallet\AddFundRequest;
use App\Jobs\SendPushNotificationJob;
use App\Models\BusinessSetting;
use App\Models\User;
use App\Services\New\AddFundBonusCategoryService;
use App\Services\New\BusinessSettingService;
use App\Services\New\CustomerService;
use App\Services\New\CustomerWalletService;
use App\Services\New\NotificationService;
use App\Services\New\ThemeService;
use App\Services\New\WalletTransactionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class SendPushNotificationJobTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Http::fake();
    }

    public function test_job_declares_retry_backoff_timeout_and_after_commit(): void
    {
        $job = $this->deviceJob();

        $this->assertSame(3, $job->tries);
        $this->assertSame([10, 60], $job->backoff);
        $this->assertSame(120, $job->timeout);
        $this->assertTrue($job->afterCommit);
    }

    public function test_admin_wallet_credit_push_is_queued_on_default(): void
    {
        $customer = new User(['f_name' => 'Test', 'email' => 'wallet@example.com']);
        $customer->id = 1;
        $customer->wallet_balance = 0;

        $customerService = Mockery::mock(CustomerService::class);
        $customerService->shouldReceive('find')->andReturn($customer);
        $customerService->shouldReceive('findForWalletUpdate')->andReturn($customer);
        $customerService->shouldReceive('updateWhere')->andReturn(true);
        $customerService->shouldReceive('incrementWalletBalance')->once()->andReturn(true);

        $businessSettingService = Mockery::mock(BusinessSettingService::class);
        $businessSettingService->shouldReceive('findBy')->andReturn(new BusinessSetting(['value' => 1]));

        $walletTransactionService = Mockery::mock(WalletTransactionService::class);
        $walletTransactionService->shouldReceive('create')->andReturn(new User);

        $walletService = Mockery::mock(CustomerWalletService::class);
        $walletService->shouldReceive('getFundAddedNotification')->andReturn([
            'token' => 'wallet-token',
            'payload' => ['title' => 'Fund added', 'type' => 'wallet'],
        ]);

        $controller = new CustomerWalletController(
            $customerService,
            $businessSettingService,
            $walletTransactionService,
            app(AddFundBonusCategoryService::class),
            $walletService,
        );

        $controller->addFund(AddFundRequest::create('/', 'POST', ['customer_id' => 1, 'amount' => 5]));

        Queue::assertPushedOn('default', SendPushNotificationJob::class, fn (SendPushNotificationJob $job): bool => $job->token === 'wallet-token' && $job->topic === null);
        Http::assertNothingSent();
    }

    public function test_theme_change_push_is_queued_on_default_topic(): void
    {
        $notificationService = Mockery::mock(NotificationService::class);
        $notificationService->shouldReceive('create')->andReturn(new User);

        $controller = new ThemeController(Mockery::mock(ThemeService::class), $notificationService);

        $controller->notifyAllTheVendors(new Request);

        Queue::assertPushedOn('default', SendPushNotificationJob::class, fn (SendPushNotificationJob $job): bool => $job->topic === 'six_valley_seller' && $job->token === null);
        Http::assertNothingSent();
    }

    public function test_failed_log_carries_no_message_body_or_personal_data(): void
    {
        $captured = null;
        Log::shouldReceive('error')->once()->andReturnUsing(function (string $message, array $context) use (&$captured): void {
            $captured = $context;
        });

        $this->deviceJob(token: 'secret-device-token')->failed(new RuntimeException('failed for user@example.com on +8801712345678 with secret-device-token'));

        $encoded = json_encode($captured);
        $this->assertStringNotContainsString('user@example.com', $encoded);
        $this->assertStringNotContainsString('01712345678', $encoded);
        $this->assertStringNotContainsString('secret-device-token', $encoded);
        $this->assertStringNotContainsString('Your code is 123456', $encoded);
        $this->assertSame('order', $captured['type']);
    }

    private function deviceJob(string $token = 'device-token'): SendPushNotificationJob
    {
        SendPushNotificationJob::toDevice(token: $token, payload: ['title' => 'Hello', 'description' => 'Your code is 123456', 'type' => 'order']);

        return Queue::pushed(SendPushNotificationJob::class)->last();
    }
}
