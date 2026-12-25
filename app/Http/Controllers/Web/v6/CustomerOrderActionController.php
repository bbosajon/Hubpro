<?php

namespace App\Http\Controllers\Web\v6;

use App\Http\Controllers\Controller;
use App\Services\New\OrderService;
use App\Services\New\OrderStatusService;
use App\Traits\PdfGenerator;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Http\RedirectResponse;

class CustomerOrderActionController extends Controller
{
    use PdfGenerator;

    private const INVOICE_RELATIONS = ['seller', 'latestEditHistory', 'shipping', 'details.product'];

    private const INVOICE_FILE_PREFIX = 'order_invoice_';

    private const PDF_TYPE_INVOICE = 'invoice';

    private const PDF_REQUEST_FROM_WEB = 'web';

    public function __construct(
        private readonly OrderService $orderService,
        private readonly OrderStatusService $orderStatusService,
    ) {}

    public function invoice(int|string $id): ?RedirectResponse
    {
        $ownerFilters = $this->getOwnerFilters(includeGuest: true);
        $order = $ownerFilters === null
            ? null
            : $this->orderService->findBy(params: ['id' => $id, ...$ownerFilters], relations: self::INVOICE_RELATIONS);

        if ($order === null) {
            return $this->invalidOrderResponse();
        }

        $invoiceView = view(themeViewName(key: 'order_invoice'), [
            'order' => $order,
            'invoiceSettings' => getWebConfig(name: 'invoice_settings'),
        ]);

        $this->generatePdf(
            view: $invoiceView,
            filePrefix: self::INVOICE_FILE_PREFIX,
            filePostfix: $order['id'],
            pdfType: self::PDF_TYPE_INVOICE,
            requestFrom: self::PDF_REQUEST_FROM_WEB,
        );

        return null;
    }

    public function cancel(int|string $id): RedirectResponse
    {
        $ownerFilters = $this->getOwnerFilters(includeGuest: false);
        $order = $ownerFilters === null
            ? null
            : $this->orderService->findBy(params: ['id' => $id, ...$ownerFilters]);

        if ($order === null) {
            return $this->invalidOrderResponse();
        }

        $isCanceled = $this->orderService->isCancellableByCustomer(order: $order)
            && $this->orderStatusService->cancelByCustomer(order: $order, customerId: (int) auth('customer')->id()) === null;

        if ($isCanceled) {
            ToastMagic::success(translate('Canceled successfully'));
        } elseif ($order['payment_method'] == OrderService::PAYMENT_METHOD_OFFLINE) {
            ToastMagic::error(translate('The order status cannot be updated as it is an offline payment'));
        } else {
            ToastMagic::error(translate('Status not changable now'));
        }

        return back();
    }

    private function getOwnerFilters(bool $includeGuest): ?array
    {
        if (auth('customer')->check()) {
            return ['customer_id' => auth('customer')->id(), 'is_guest' => '0'];
        }

        if ($includeGuest && session('guest_id')) {
            return ['customer_id' => session('guest_id'), 'is_guest' => 1];
        }

        return null;
    }

    private function invalidOrderResponse(): RedirectResponse
    {
        ToastMagic::warning(translate('Invalid order'));

        return back();
    }
}
