<?php

namespace App\Listeners;

use App\Events\OrderPlacedEvent;
use App\Services\New\OrderService;
use App\Services\New\ReferralCustomerService;
use App\Traits\EmailTemplateTrait;
use App\Traits\PushNotificationTrait;
use App\Traits\QueuedNotificationListenerTrait;
use App\Utils\OrderInvoicePdf;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

class OrderPlacedListener implements ShouldQueue
{
    use EmailTemplateTrait, InteractsWithQueue {
        EmailTemplateTrait::delete insteadof InteractsWithQueue;
    }
    use PushNotificationTrait;
    use QueuedNotificationListenerTrait {
        failed as reportListenerFailure;
    }

    private const DELIVERY_MAIL = 'mail';

    private const DELIVERY_PUSH = 'push';

    private const MAIL_ORDER_RELATIONS = ['details', 'shippingAddress', 'billingAddress'];

    private const NOTIFICATION_ORDER_RELATIONS = ['customer', 'seller.shop'];

    public string $queue = 'high';

    public function __construct(
        private readonly OrderService $orderService,
        private readonly ReferralCustomerService $referralCustomerService,
    ) {}

    public function handle(OrderPlacedEvent $event): void
    {
        $deliveries = [];

        if ($event->email) {
            $deliveries[self::DELIVERY_MAIL] = fn () => $this->sendMail($event);
        }

        if ($event->notification) {
            $deliveries[self::DELIVERY_PUSH] = fn () => $this->sendNotification($event);
        }

        $this->deliverToEachRecipient(job: $this->job, deliveries: $deliveries);
    }

    public function failed(object $event, Throwable $exception): void
    {
        $this->reportListenerFailure(event: $event, exception: $exception);

        $this->removeMailAttachment(data: $event->data ?? null);
    }

    private function sendMail(OrderPlacedEvent $event): void
    {
        $order = $this->findEventOrder(event: $event, relations: self::MAIL_ORDER_RELATIONS);

        if ($order === null) {
            return;
        }

        $language = $this->findMailRecipientLanguage(userType: $event->data['userType'] ?? null, email: $event->email);
        $data = $this->withInvoiceAttachment(data: [...$event->data, 'order' => $order], language: $language);

        try {
            $this->sendingMailOrFail(sendMailTo: $event->email, userType: $data['userType'], templateName: $data['templateName'], data: $data, language: $language);
        } catch (Throwable $exception) {
            $this->removeRegeneratedInvoice(data: $data, eventData: $event->data);

            throw $exception;
        }
    }

    private function removeRegeneratedInvoice(array $data, ?array $eventData): void
    {
        if (($data['attachmentPath'] ?? null) !== ($eventData['attachmentPath'] ?? null)) {
            $this->removeMailAttachment(data: $data);
        }
    }

    private function withInvoiceAttachment(array $data, ?string $language): array
    {
        if (! isset($data['invoiceOrderId'])) {
            return $data;
        }

        $order = $this->orderService->find(id: $data['invoiceOrderId'], relations: ['seller', 'shipping']);

        if ($order === null) {
            return $data;
        }

        try {
            $data['attachmentPath'] = OrderInvoicePdf::store(order: $order, language: $language);
        } catch (Throwable $exception) {
            report($exception);
        }

        return $data;
    }

    private function findEventOrder(OrderPlacedEvent $event, array $relations): ?Model
    {
        $orderId = $event->orderId();

        return $orderId === null ? null : $this->orderService->findInAnyBusinessModule(id: $orderId, relations: $relations);
    }

    private function sendNotification(OrderPlacedEvent $event): void
    {
        $order = $this->findEventOrder(event: $event, relations: self::NOTIFICATION_ORDER_RELATIONS);

        if ($order === null) {
            return;
        }

        $this->sendOrderNotification(key: $event->notification->key, type: $event->notification->type, order: $order);

        if ($order['is_guest'] || ! isset($order?->customer?->id)) {
            return;
        }

        $referralCustomer = $this->referralCustomerService->findBy(params: ['user_id' => $order->customer->id]);

        if ($referralCustomer !== null && $referralCustomer->ordered_notify != 1) {
            $this->referralCustomerService->updateWhere(params: ['user_id' => $order->customer->id], data: ['ordered_notify' => 1]);
        }
    }
}
