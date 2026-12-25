<?php

namespace Tests\Feature\Contract;

use App\Listeners\AdminPasswordResetListener;
use App\Listeners\DeliverymanPasswordResetListener;
use App\Listeners\DigitalProductOtpVerificationListener;
use App\Listeners\EmailVerificationListener;
use App\Listeners\OtpSmsListener;
use App\Listeners\PasswordResetListener;
use Illuminate\Contracts\Queue\ShouldQueue;
use PHPUnit\Framework\Attributes\Test;

class QueuedListenersContractTest extends ContractTestCase
{
    private const HIGH = [
        'OrderPlacedListener', 'OrderStatusListener', 'CustomerBlockedPushListener',
    ];

    private const IMMEDIATE = [
        OtpSmsListener::class, EmailVerificationListener::class, PasswordResetListener::class,
        AdminPasswordResetListener::class, DeliverymanPasswordResetListener::class,
        DigitalProductOtpVerificationListener::class,
    ];

    private const DEFAULT = [
        'AddFundToWalletListener', 'CashCollectListener', 'ChattingListener',
        'CustomerRegistrationListener', 'CustomerStatusUpdateListener',
        'DigitalProductDownloadListener', 'MaintenanceModeNotificationListener',
        'OrderEditDuePaymentListener', 'OrderEditListener', 'OrderEditReturnPaymentListener',
        'ProductRequestStatusUpdateListener', 'RefundListener', 'RequestProductRestockListener',
        'RestockProductNotificationListener', 'SendReferralRegistrationNotificationListener',
        'VendorRegistrationListener', 'WithdrawStatusUpdateListener',
    ];

    #[Test]
    public function notification_listeners_are_queued_on_named_queues_with_backoff(): void
    {
        foreach (self::HIGH as $name) {
            $this->assertListenerQueued($name, 'high');
        }
        foreach (self::DEFAULT as $name) {
            $this->assertListenerQueued($name, 'default');
        }
    }

    #[Test]
    public function verification_code_listeners_send_inside_the_request(): void
    {
        foreach (self::IMMEDIATE as $listener) {
            $this->assertFalse(is_subclass_of($listener, ShouldQueue::class), class_basename($listener).' must send the code inside the request, not on a queue.');
        }
    }

    private function assertListenerQueued(string $name, string $expectedQueue): void
    {
        $class = "App\\Listeners\\{$name}";
        $listener = app($class);

        $this->assertInstanceOf(ShouldQueue::class, $listener, "{$name} must implement ShouldQueue.");
        $this->assertSame($expectedQueue, $listener->queue, "{$name} must be on the '{$expectedQueue}' queue.");
        $this->assertSame(3, $listener->tries, "{$name} must set tries for external-service retries.");
        $this->assertSame([10, 30, 60], $listener->backoff, "{$name} must set a backoff schedule.");
    }
}
