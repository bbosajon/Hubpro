<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Events\OrderEditDuePaymentEvent;
use App\Events\OrderEditEvent;
use App\Events\OrderEditReturnPaymentEvent;
use App\Events\OrderPlacedEvent;
use App\Listeners\OrderEditDuePaymentListener;
use App\Listeners\OrderEditListener;
use App\Listeners\OrderEditReturnPaymentListener;
use App\Listeners\OrderPlacedListener;
use App\Mail\SendMail;
use App\Models\EmailTemplate;
use App\Models\Order;
use App\Services\New\EmailTemplateService;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class OrderNotificationPayloadTest extends TestCase
{
    use DatabaseTransactions;

    private const PUSH_CLIENT_EMAIL = 'order-notification-payload@example.com';

    private const CUSTOMER_TOKEN = 'order-payload-customer-token';

    private const ADMIN_EMAIL = 'order-payload-admin@example.com';

    private const MAX_PAYLOAD_BYTES = 3072;

    private int $orderId;

    protected function setUp(): void
    {
        parent::setUp();

        $customerId = (int) DB::table('users')->insertGetId([
            'name' => 'Payload customer', 'f_name' => 'Payload', 'l_name' => 'Customer', 'email' => 'payload-'.Str::lower(Str::random(10)).'@example.com',
            'phone' => '01'.random_int(100000000, 999999999), 'password' => bcrypt(Str::random(16)), 'cm_firebase_token' => self::CUSTOMER_TOKEN,
            'app_language' => 'en', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->orderId = (int) DB::table('orders')->max('id') + random_int(100000, 900000);
        DB::table('orders')->insert([
            'id' => $this->orderId, 'business_module' => BusinessModule::RETAIL, 'customer_id' => $customerId, 'is_guest' => 0,
            'seller_id' => 1, 'seller_is' => 'admin', 'order_type' => 'default_type', 'order_status' => OrderService::STATUS_CONFIRMED,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID, 'payment_method' => 'digital_payment', 'order_amount' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('notification_messages')->where(['business_module' => 'retail', 'user_type' => 'customer', 'key' => 'order_confirmation_message'])->update(['status' => 1]);
        EmailTemplate::query()->firstOrCreate(
            ['user_type' => 'admin', 'template_name' => 'order-received'],
            app(EmailTemplateService::class)->getDefaultAttributes(userType: 'admin', templateName: 'order-received'),
        )->forceFill(['status' => 1])->save();

        RequestMemo::forget(key: 'web-config:value:push_notification_key');
        RequestMemo::remember(key: 'web-config:value:push_notification_key', resolver: fn () => [
            'project_id' => 'order-notification-payload',
            'client_email' => self::PUSH_CLIENT_EMAIL,
            'private_key' => 'unused-because-the-access-token-is-cached',
        ]);
        Cache::put('fcm_access_token_'.md5(self::PUSH_CLIENT_EMAIL), 'order-payload-access-token', 600);
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'projects/order-payload/messages/1'], 200)]);
        Mail::fake();
        $this->setMailStatus(isActive: true);
    }

    #[Test]
    public function a_placed_order_queues_an_id_only_payload_under_three_kilobytes(): void
    {
        Queue::fake();
        $order = Order::query()->with(['customer', 'details', 'seller'])->find($this->orderId);
        $orderService = app(OrderService::class);

        $orderService->dispatchPlacedOrderEvents(
            notifications: $orderService->getPlacedOrderNotifications(order: $order, seller: null, isCustomerNotified: true),
            mails: [['email' => self::ADMIN_EMAIL, 'data' => $this->adminMailData(order: $order)]],
        );

        Queue::assertPushed(CallQueuedListener::class, 2);
        Queue::assertPushed(CallQueuedListener::class, function (CallQueuedListener $job): bool {
            $payload = serialize($job);

            $this->assertSame(OrderPlacedListener::class, $job->class);
            $this->assertLessThan(self::MAX_PAYLOAD_BYTES, strlen($payload));
            $this->assertStringNotContainsString(Order::class, $payload);
            $this->assertSame($this->orderId, $job->data[0]->orderId());

            return true;
        });
    }

    #[Test]
    public function a_failing_dispatch_after_commit_keeps_the_placement_result_and_the_remaining_events(): void
    {
        Queue::fake();
        Log::spy();
        $order = Order::query()->with(['customer', 'details', 'seller'])->find($this->orderId);
        $orderService = app(OrderService::class);
        $notifications = [
            (object) ['key' => OrderService::NOTIFICATION_NEW_ORDER, 'type' => OrderService::NOTIFICATION_TYPE_SELLER, 'orderId' => $this->orderId],
            ...$orderService->getPlacedOrderNotifications(order: $order, seller: null, isCustomerNotified: true),
        ];
        $dispatchedTypes = [];
        Event::listen(OrderPlacedEvent::class, function (OrderPlacedEvent $event) use (&$dispatchedTypes): void {
            $dispatchedTypes[] = $event->notification?->type ?? 'mail';

            if ($event->notification?->type === OrderService::NOTIFICATION_TYPE_SELLER) {
                throw new RuntimeException('jobs insert failed');
            }
        });

        $placement = DB::transaction(function () use ($orderService, $notifications, $order): array {
            DB::afterCommit(fn () => $orderService->dispatchPlacedOrderEvents(
                notifications: $notifications,
                mails: [['email' => self::ADMIN_EMAIL, 'data' => $this->adminMailData(order: $order)]],
            ));

            return ['order_ids' => [$this->orderId]];
        });

        $this->assertSame(['order_ids' => [$this->orderId]], $placement);
        $this->assertSame([OrderService::NOTIFICATION_TYPE_SELLER, OrderService::NOTIFICATION_TYPE_CUSTOMER, 'mail'], $dispatchedTypes);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'Order placed event dispatch failed'
            && $context === ['order_id' => $this->orderId, 'exception' => RuntimeException::class])->once();
    }

    #[Test]
    public function a_legacy_producer_passing_the_order_model_is_normalised_to_its_id(): void
    {
        $order = Order::query()->find($this->orderId);

        $event = new OrderPlacedEvent(notification: (object) ['key' => 'confirmed', 'type' => 'customer', 'order' => $order]);
        $mailEvent = new OrderPlacedEvent(email: self::ADMIN_EMAIL, data: $this->adminMailData(order: $order));

        $this->assertSame($this->orderId, $event->orderId);
        $this->assertSame(['key' => 'confirmed', 'type' => 'customer'], (array) $event->notification);
        $this->assertSame($this->orderId, $mailEvent->orderId());
        $this->assertArrayNotHasKey('order', $mailEvent->data);
        $this->assertSame('invoice-order-key-kept', $mailEvent->data['invoiceOrderId']);
    }

    #[Test]
    public function an_old_shape_push_payload_still_reaches_the_customer(): void
    {
        $event = unserialize($this->oldShapeEventPayload(
            notification: sprintf('O:8:"stdClass":3:{%s%s%s%s%s%s}', $this->serializedString('key'), $this->serializedString('confirmed'), $this->serializedString('type'), $this->serializedString('customer'), $this->serializedString('order'), $this->oldShapeOrder()),
            data: 'N;',
            email: 'N;',
        ));

        $this->assertInstanceOf(OrderPlacedEvent::class, $event);
        $this->assertSame($this->orderId, $event->orderId());

        app(OrderPlacedListener::class)->handle($event);

        $this->assertSame(1, $this->pushesToCustomer());
        Mail::assertNothingSent();
    }

    #[Test]
    public function an_old_shape_mail_payload_still_reaches_the_admin(): void
    {
        $event = unserialize($this->oldShapeEventPayload(
            notification: 'N;',
            data: sprintf('a:5:{%s%s%s%s%s%s%s%s%s%s}', $this->serializedString('subject'), $this->serializedString('New order received'), $this->serializedString('userType'), $this->serializedString('admin'), $this->serializedString('templateName'), $this->serializedString('order-received'), $this->serializedString('orderId'), 'i:'.$this->orderId.';', $this->serializedString('order'), $this->oldShapeOrder()),
            email: $this->serializedString(self::ADMIN_EMAIL),
        ));

        $this->assertSame($this->orderId, $event->orderId());

        app(OrderPlacedListener::class)->handle($event);

        Mail::assertSent(SendMail::class, fn (SendMail $mail): bool => $mail->hasTo(self::ADMIN_EMAIL));
        $this->assertSame(0, $this->pushesToCustomer());
    }

    #[Test]
    public function no_order_mail_is_sent_while_mail_is_turned_off(): void
    {
        $this->setMailStatus(isActive: false);
        $event = new OrderPlacedEvent(email: self::ADMIN_EMAIL, data: ['userType' => 'admin', 'templateName' => 'order-received', 'orderId' => $this->orderId]);

        app(OrderPlacedListener::class)->handle($event);

        Mail::assertNothingSent();
    }

    #[Test]
    public function the_placed_order_listener_skips_quietly_when_the_order_is_gone(): void
    {
        $event = new OrderPlacedEvent(notification: (object) ['key' => 'confirmed', 'type' => 'customer', 'orderId' => $this->orderId]);
        $mailEvent = new OrderPlacedEvent(email: self::ADMIN_EMAIL, data: ['userType' => 'admin', 'templateName' => 'order-received', 'orderId' => $this->orderId]);
        DB::table('orders')->where('id', $this->orderId)->delete();

        app(OrderPlacedListener::class)->handle($event);
        app(OrderPlacedListener::class)->handle($mailEvent);

        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    #[Test]
    #[DataProvider('editEventListeners')]
    public function an_edit_notification_carries_the_id_and_reaches_the_customer(string $eventClass, string $listenerClass): void
    {
        $event = new $eventClass(notification: (object) ['key' => 'confirmed', 'type' => 'customer', 'order' => Order::query()->find($this->orderId)]);

        $this->assertSame($this->orderId, $event->orderId);
        $this->assertStringNotContainsString(Order::class, serialize($event));

        app($listenerClass)->handle(unserialize(serialize($event)));

        $this->assertSame(1, $this->pushesToCustomer());
    }

    #[Test]
    #[DataProvider('editEventListeners')]
    public function an_edit_listener_skips_quietly_when_the_order_is_gone(string $eventClass, string $listenerClass): void
    {
        $event = new $eventClass(notification: (object) ['key' => 'confirmed', 'type' => 'customer', 'orderId' => $this->orderId]);
        DB::table('orders')->where('id', $this->orderId)->delete();

        app($listenerClass)->handle($event);

        Http::assertNothingSent();
    }

    public static function editEventListeners(): array
    {
        return [
            'order edit' => [OrderEditEvent::class, OrderEditListener::class],
            'edit due payment' => [OrderEditDuePaymentEvent::class, OrderEditDuePaymentListener::class],
            'edit return payment' => [OrderEditReturnPaymentEvent::class, OrderEditReturnPaymentListener::class],
        ];
    }

    private function adminMailData(Order $order): array
    {
        return [
            'subject' => 'New order received',
            'title' => 'New order received',
            'userType' => 'admin',
            'templateName' => 'order-received',
            'order' => $order,
            'orderId' => $order['id'],
            'adminName' => 'Payload admin',
            'invoiceOrderId' => 'invoice-order-key-kept',
        ];
    }

    private function oldShapeEventPayload(string $notification, string $data, string $email): string
    {
        return sprintf(
            'O:27:"App\Events\OrderPlacedEvent":3:{%s%s%s%s%s%s}',
            $this->serializedString('notification'), $notification,
            $this->serializedString('email'), $email,
            $this->serializedString('data'), $data,
        );
    }

    private function oldShapeOrder(): string
    {
        return sprintf('O:16:"App\Models\Order":2:{s:13:"%s";a:1:{s:2:"id";i:%d;}s:6:"exists";b:1;}', "\0*\0attributes", $this->orderId);
    }

    private function serializedString(string $value): string
    {
        return sprintf('s:%d:"%s";', strlen($value), $value);
    }

    private function pushesToCustomer(): int
    {
        return Http::recorded(fn (Request $request): bool => ($request['message']['token'] ?? null) === self::CUSTOMER_TOKEN)->count();
    }

    private function setMailStatus(bool $isActive): void
    {
        foreach (['mail_config', 'mail_config_sendgrid'] as $index => $setting) {
            RequestMemo::forget(key: 'web-config:value:'.$setting);
            RequestMemo::remember(key: 'web-config:value:'.$setting, resolver: fn (): array => ['status' => $isActive && $index === 0 ? 1 : 0]);
        }
    }
}
