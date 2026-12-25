<?php

namespace Tests\Feature\Queue;

use App\Events\OrderPlacedEvent;
use App\Events\OrderStatusEvent;
use App\Events\PasswordResetEvent;
use App\Events\RefundEvent;
use App\Events\VendorRegistrationEvent;
use App\Exceptions\OtpDeliveryFailedException;
use App\Listeners\OrderPlacedListener;
use App\Listeners\OrderStatusListener;
use App\Listeners\PasswordResetListener;
use App\Listeners\RefundListener;
use App\Listeners\VendorRegistrationListener;
use App\Models\DeliveryMan;
use App\Models\EmailTemplate;
use App\Models\Order;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\EmailTemplateService;
use App\Traits\QueuedNotificationListenerTrait;
use App\Utils\RequestMemo;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Modules\Auction\app\Traits\QueuedOnAuctionNotificationsQueue;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;
use Throwable;

class QueuedListenerFailureTest extends TestCase
{
    use DatabaseTransactions;
    use PinsBusinessSettings;

    private const PUSH_CLIENT_EMAIL = 'queued-listener-failure@example.com';

    private const LISTENER_DIRECTORIES = ['app/Listeners', 'Modules/*/app/Listeners'];

    private const ORDER_ID = 987654321;

    private const DELIVERY_MAN_ID = 987654;

    #[Test]
    public function a_failing_mail_retries_the_vendor_registration_listener_three_times_then_records_the_failure(): void
    {
        config(['queue.default' => 'database']);
        DB::table('jobs')->delete();
        $this->activateMailTemplate(userType: 'vendor', templateName: 'registration');
        Mail::shouldReceive('to')->times(3)->andThrow(new RuntimeException('smtp unavailable'));
        Log::spy();

        event(new VendorRegistrationEvent(email: 'queued-failure@example.com', data: ['userType' => 'vendor', 'templateName' => 'registration', 'vendorName' => 'Queued vendor']));

        $this->assertSame(1, $this->pendingListenerJobs(listener: VendorRegistrationListener::class)->count());
        $this->assertSame(3, $this->pendingListenerJobs(listener: VendorRegistrationListener::class)->first()->payload['maxTries']);

        foreach (range(1, 3) as $attempt) {
            $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'default'])->assertExitCode(0);
            $this->travel(61)->seconds();
        }

        $this->assertSame(0, $this->pendingListenerJobs(listener: VendorRegistrationListener::class)->count());
        $this->assertTrue(DB::table('failed_jobs')->where('payload', 'like', '%VendorRegistrationListener%')->where('exception', 'like', '%smtp unavailable%')->exists());

        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'Queued listener failed'
            && $context['listener'] === VendorRegistrationListener::class
            && $context['event'] === VendorRegistrationEvent::class
            && $context['recipient_type'] === 'vendor'
            && array_keys($context) === ['listener', 'event', 'recipient_type', 'order_id', 'exception', 'error'])->once();
    }

    #[Test]
    public function a_failing_password_reset_mail_fails_the_request_at_once_and_queues_nothing(): void
    {
        config(['queue.default' => 'database']);
        DB::table('jobs')->delete();
        $this->activateMailTemplate(userType: 'vendor', templateName: 'forgot-password');
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('smtp unavailable'));

        $exception = $this->captureException(fn () => event(new PasswordResetEvent(email: 'sync-failure@example.com', data: ['userType' => 'vendor', 'templateName' => 'forgot-password', 'vendorName' => 'Sync vendor'])));

        $this->assertInstanceOf(OtpDeliveryFailedException::class, $exception);
        $this->assertSame('smtp unavailable', $exception->getPrevious()?->getMessage());
        $this->assertSame(0, $this->pendingListenerJobs(listener: PasswordResetListener::class)->count());
    }

    #[Test]
    public function a_queued_listener_carries_the_retry_schedule_and_timeout(): void
    {
        $listener = new VendorRegistrationListener;

        $this->assertSame(3, $listener->tries);
        $this->assertSame([10, 30, 60], $listener->backoff);
        $this->assertSame(120, $listener->timeout);
        $this->assertSame('default', $listener->queue);
    }

    #[Test]
    public function a_server_error_from_fcm_makes_the_order_status_listener_throw(): void
    {
        $this->givenPushCredentials();
        Http::fake(['fcm.googleapis.com/*' => Http::response(['error' => ['status' => 'UNAVAILABLE']], 503)]);

        $exception = $this->captureException(fn () => app(OrderStatusListener::class)->handle(new OrderStatusEvent(key: 'confirmed', type: 'customer', order: $this->orderWithPushableCustomer())));

        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertStringContainsString('status 503', $exception->getMessage());
        Http::assertSentCount(1);
    }

    #[Test]
    public function a_rate_limited_fcm_response_makes_the_order_status_listener_throw(): void
    {
        $this->givenPushCredentials();
        Http::fake(['fcm.googleapis.com/*' => Http::response(['error' => ['status' => 'RESOURCE_EXHAUSTED']], 429)]);

        $exception = $this->captureException(fn () => app(OrderStatusListener::class)->handle(new OrderStatusEvent(key: 'confirmed', type: 'customer', order: $this->orderWithPushableCustomer())));

        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertStringContainsString('status 429', $exception->getMessage());
        Http::assertSentCount(1);
    }

    #[Test]
    public function a_failed_delivery_man_push_keeps_exactly_one_notification_row_across_retries(): void
    {
        $this->givenPushCredentials();
        Http::fake(['fcm.googleapis.com/*' => Http::response(['error' => ['status' => 'UNAVAILABLE']], 503)]);
        $event = new OrderStatusEvent(key: 'new_order_assigned_message', type: 'delivery_man', order: $this->orderWithPushableDeliveryMan());

        foreach (range(1, 3) as $attempt) {
            $exception = $this->captureException(fn () => $this->orderStatusListenerOnJob(jobId: 'delivery-man-retry-job')->handle($event));

            $this->assertInstanceOf(RuntimeException::class, $exception);
        }

        Http::assertSentCount(3);
        $this->assertSame(1, $this->deliveryManNotificationRows());
    }

    #[Test]
    public function a_delivery_man_push_retry_after_a_failure_writes_no_second_notification_row(): void
    {
        $this->givenPushCredentials();
        Http::fakeSequence('fcm.googleapis.com/*')
            ->push(['error' => ['status' => 'UNAVAILABLE']], 503)
            ->push(['name' => 'projects/queued/messages/1'], 200);
        $event = new OrderStatusEvent(key: 'new_order_assigned_message', type: 'delivery_man', order: $this->orderWithPushableDeliveryMan());

        $exception = $this->captureException(fn () => $this->orderStatusListenerOnJob(jobId: 'delivery-man-recovery-job')->handle($event));

        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertSame(1, $this->deliveryManNotificationRows());

        $this->orderStatusListenerOnJob(jobId: 'delivery-man-recovery-job')->handle($event);

        Http::assertSentCount(2);
        $this->assertSame(1, $this->deliveryManNotificationRows());
    }

    #[Test]
    public function a_refund_retry_pushes_only_the_recipient_that_failed(): void
    {
        $this->givenPushCredentials();
        $customerAttempts = 0;
        Http::fake(function (Request $request) use (&$customerAttempts) {
            if ($request['message']['token'] === 'customer-token' && $customerAttempts++ === 0) {
                return Http::response(['error' => ['status' => 'UNAVAILABLE']], 503);
            }

            return Http::response(['name' => 'projects/queued/messages/1'], 200);
        });
        $event = new RefundEvent(status: RefundListener::STATUS_REFUND_REQUESTED, order: $this->refundOrder(), refund: ['id' => 55], orderDetails: null);

        $exception = $this->captureException(fn () => $this->refundListenerOnJob(jobId: 'refund-retry-job')->handle($event));

        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertSame(1, $this->pushesTo(token: 'seller-token'));
        $this->assertSame(1, $this->pushesTo(token: 'customer-token'));

        $this->refundListenerOnJob(jobId: 'refund-retry-job')->handle($event);

        $this->assertSame(1, $this->pushesTo(token: 'seller-token'));
        $this->assertSame(2, $this->pushesTo(token: 'customer-token'));
    }

    #[Test]
    public function a_finally_failed_order_placed_mail_removes_its_prebuilt_attachment(): void
    {
        Log::spy();
        $attachmentPath = tempnam(sys_get_temp_dir(), 'queued-invoice');
        $event = new OrderPlacedEvent(email: 'buyer@example.com', data: ['userType' => 'customer', 'templateName' => 'order-place', 'orderId' => self::ORDER_ID, 'attachmentPath' => $attachmentPath]);

        app(OrderPlacedListener::class)->failed($event, new RuntimeException('smtp unavailable'));

        $this->assertFileDoesNotExist($attachmentPath);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'Queued listener failed' && $context['listener'] === OrderPlacedListener::class)->once();
    }

    #[Test]
    public function a_failure_log_redacts_emails_and_phone_numbers(): void
    {
        Log::spy();

        (new VendorRegistrationListener)->failed(
            new VendorRegistrationEvent(email: 'buyer@example.com', data: ['userType' => 'vendor', 'templateName' => 'registration']),
            new RuntimeException('Recipient <buyer@example.com> rejected, sms to +880 1712-345678 failed'),
        );

        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'Queued listener failed'
            && $context['exception'] === RuntimeException::class
            && ! str_contains($context['error'], 'buyer@example.com')
            && ! str_contains($context['error'], '345678')
            && str_contains($context['error'], '[email]')
            && str_contains($context['error'], '[number]'))->once();
    }

    #[Test]
    public function an_unregistered_token_from_fcm_is_logged_and_not_retried(): void
    {
        $this->givenPushCredentials();
        Http::fake(['fcm.googleapis.com/*' => Http::response(['error' => ['status' => 'NOT_FOUND']], 404)]);
        Log::spy();

        app(OrderStatusListener::class)->handle(new OrderStatusEvent(key: 'confirmed', type: 'customer', order: $this->orderWithPushableCustomer()));

        Http::assertSentCount(1);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => $message === 'FCM push was rejected' && $context['status'] === 404)->once();
    }

    #[Test]
    public function every_queued_listener_reports_its_failures_and_retries(): void
    {
        $queuedListeners = $this->queuedListenerClasses();

        $this->assertNotEmpty($queuedListeners);

        foreach ($queuedListeners as $listener) {
            $traits = class_uses_recursive($listener);

            $this->assertTrue(
                in_array(QueuedNotificationListenerTrait::class, $traits, true) || in_array(QueuedOnAuctionNotificationsQueue::class, $traits, true),
                $listener.' must use QueuedNotificationListenerTrait or QueuedOnAuctionNotificationsQueue',
            );
            $this->assertTrue(method_exists($listener, 'failed'), $listener.' must declare failed()');
        }
    }

    private function activateMailTemplate(string $userType, string $templateName): void
    {
        $this->pinBusinessSetting(type: 'mail_config', value: ['status' => 1] + (array) json_decode((string) DB::table('business_settings')->where('type', 'mail_config')->value('value'), true));
        EmailTemplate::query()->firstOrCreate(
            ['user_type' => $userType, 'template_name' => $templateName],
            app(EmailTemplateService::class)->getDefaultAttributes(userType: $userType, templateName: $templateName),
        )->forceFill(['status' => 1])->save();
    }

    private function pendingListenerJobs(string $listener)
    {
        return DB::table('jobs')->get()
            ->map(fn (object $job): object => (object) ['payload' => json_decode($job->payload, true)])
            ->filter(fn (object $job): bool => ($job->payload['displayName'] ?? null) === $listener)
            ->values();
    }

    private function captureException(callable $callback): ?Throwable
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            return $exception;
        }

        return null;
    }

    private function orderWithPushableDeliveryMan(): Order
    {
        $order = new Order;
        $order->id = self::ORDER_ID;
        $order->delivery_man_id = self::DELIVERY_MAN_ID;
        $order->deliveryman_charge = 0;
        $order->order_status = 'confirmed';
        $order->setRelation('customer', null);
        $order->setRelation('seller', null);
        $order->setRelation('deliveryMan', new DeliveryMan(['f_name' => 'Queued', 'l_name' => 'Rider', 'fcm_token' => 'delivery-man-token', 'app_language' => 'en']));

        DB::table('notification_messages')->where(['business_module' => 'retail', 'user_type' => 'delivery_man', 'key' => 'new_order_assigned_message'])->update(['status' => 1, 'message' => 'New order {orderId} assigned to you']);

        return $order;
    }

    private function refundOrder(): Order
    {
        $seller = new Seller(['f_name' => 'Queued', 'l_name' => 'Seller', 'app_language' => 'en']);
        $seller->cm_firebase_token = 'seller-token';
        $seller->setRelation('shop', null);

        $order = new Order;
        $order->id = self::ORDER_ID;
        $order->seller_is = 'seller';
        $order->business_module = 'wholesale';
        $order->setRelation('customer', new User(['f_name' => 'Queued', 'l_name' => 'Customer', 'cm_firebase_token' => 'customer-token', 'app_language' => 'en']));
        $order->setRelation('seller', $seller);
        $order->setRelation('deliveryMan', null);

        DB::table('notification_messages')->where(['business_module' => 'wholesale', 'key' => 'refund_request_message'])->whereIn('user_type', ['seller', 'customer'])->update(['status' => 1]);

        return $order;
    }

    private function refundListenerOnJob(string $jobId): RefundListener
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('uuid')->andReturn($jobId);

        $listener = app(RefundListener::class);
        $listener->setJob($job);

        return $listener;
    }

    private function orderStatusListenerOnJob(string $jobId): OrderStatusListener
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('uuid')->andReturn($jobId);

        $listener = app(OrderStatusListener::class);
        $listener->setJob($job);

        return $listener;
    }

    private function pushesTo(string $token): int
    {
        return Http::recorded(fn (Request $request): bool => ($request['message']['token'] ?? null) === $token)->count();
    }

    private function deliveryManNotificationRows(): int
    {
        return DB::table('deliveryman_notifications')->where(['order_id' => self::ORDER_ID, 'delivery_man_id' => self::DELIVERY_MAN_ID])->count();
    }

    private function orderWithPushableCustomer(): Order
    {
        $order = new Order;
        $order->id = self::ORDER_ID;
        $order->setRelation('customer', new User(['f_name' => 'Queued', 'l_name' => 'Customer', 'cm_firebase_token' => 'device-token', 'app_language' => 'en']));
        $order->setRelation('seller', null);
        $order->setRelation('deliveryMan', null);

        DB::table('notification_messages')->where(['business_module' => 'retail', 'user_type' => 'customer', 'key' => 'order_confirmation_message'])->update(['status' => 1]);

        return $order;
    }

    private function givenPushCredentials(): void
    {
        RequestMemo::forget(key: 'web-config:value:push_notification_key');
        RequestMemo::remember(key: 'web-config:value:push_notification_key', resolver: fn () => [
            'project_id' => 'queued-listener-failure',
            'client_email' => self::PUSH_CLIENT_EMAIL,
            'private_key' => 'unused-because-the-access-token-is-cached',
        ]);

        Cache::put('fcm_access_token_'.md5(self::PUSH_CLIENT_EMAIL), 'queued-listener-access-token', 600);
    }

    private function queuedListenerClasses(): array
    {
        return collect(self::LISTENER_DIRECTORIES)
            ->flatMap(fn (string $directory): array => glob(base_path($directory.'/*.php')))
            ->map(fn (string $path): ?string => $this->classFromFile(path: $path))
            ->filter(fn (?string $class): bool => $class !== null && class_exists($class) && is_subclass_of($class, ShouldQueue::class))
            ->values()
            ->all();
    }

    private function classFromFile(string $path): ?string
    {
        $source = file_get_contents($path);

        if (! preg_match('/^namespace\s+([^;]+);/m', $source, $namespace) || ! preg_match('/^class\s+(\w+)/m', $source, $class)) {
            return null;
        }

        return $namespace[1].'\\'.$class[1];
    }
}
