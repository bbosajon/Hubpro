<?php

namespace App\Http\Controllers\Vendor\DeliveryMan;

use App\Events\CashCollectEvent;
use App\Http\Controllers\BaseController;
use App\Http\Requests\Vendor\DeliveryMan\WalletRequest;
use App\Services\New\DeliveryManService;
use App\Services\New\DeliveryManTransactionService;
use App\Services\New\DeliverymanWalletService;
use App\Services\New\OrderService;
use App\Services\New\OrderStatusHistoryService;
use App\Services\New\VendorWalletService;
use App\Services\New\WithdrawRequestService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\RedirectResponse;

class DeliveryManWalletController extends BaseController
{
    private const TRANSACTION_TYPE_CASH_IN_HAND = 'cash_in_hand';

    private const USER_TYPE_SELLER = 'seller';

    public function __construct(
        private readonly DeliveryManService $deliveryManService,
        private readonly DeliverymanWalletService $deliverymanWalletService,
        private readonly DeliveryManTransactionService $deliveryManTransactionService,
        private readonly OrderService $orderService,
        private readonly OrderStatusHistoryService $orderStatusHistoryService,
        private readonly VendorWalletService $vendorWalletService,
        private readonly WithdrawRequestService $withdrawRequestService,
    ) {}

    public function index(?Request $request, string|int|null $type = null): \Illuminate\Contracts\View\View|Collection|LengthAwarePaginator|null|callable|\Illuminate\Http\RedirectResponse
    {
        return $this->getView(request: $request ?? request(), id: $type);
    }

    public function getView(Request $request, string|int $id): RedirectResponse|View
    {
        $deliveryMan = $this->findVendorDeliveryMan(id: $id);
        $withdrawStatus = $this->withdrawStatus(status: $request['withdraw_status']);
        $withdrawScope = ['delivery_man_id' => $deliveryMan['id'], 'seller_id' => (int) auth('seller')->id()];

        return view('vendor-views.delivery-man.wallet.index', [
            'deliveryMan' => $deliveryMan,
            'balances' => $this->deliverymanWalletService->getBalanceSummary(deliverymanId: (int) $deliveryMan['id']),
            'withdrawStatus' => $withdrawStatus,
            'withdrawStatusCounts' => $this->withdrawRequestService->getStatusCounts(filters: $withdrawScope),
            'withdrawRequests' => $this->withdrawRequestService->getList(
                dataLimit: getWebConfig(name: 'pagination_limit'),
                page: $request['page'],
                relations: ['deliveryMan'],
                filters: $withdrawScope + $this->withdrawApprovalFilter(status: $withdrawStatus),
                sortBy: WithdrawRequestService::SORT_NEWEST_ID,
            )->appends(['withdraw_status' => $withdrawStatus]),
        ]);
    }

    private function withdrawStatus(?string $status): string
    {
        return in_array($status, [WithdrawRequestService::STATUS_PENDING, WithdrawRequestService::STATUS_APPROVED, WithdrawRequestService::STATUS_DENIED], true)
            ? $status
            : WithdrawRequestService::STATUS_ALL;
    }

    /** @return array<string, int> */
    private function withdrawApprovalFilter(string $status): array
    {
        return match ($status) {
            WithdrawRequestService::STATUS_PENDING => ['approved' => WithdrawRequestService::APPROVAL_PENDING],
            WithdrawRequestService::STATUS_APPROVED => ['approved' => WithdrawRequestService::APPROVAL_APPROVED],
            WithdrawRequestService::STATUS_DENIED => ['approved' => WithdrawRequestService::APPROVAL_DENIED],
            default => [],
        };
    }

    public function getOrderHistory(Request $request, string|int $id): RedirectResponse|View
    {
        $searchValue = $request['search'];
        $deliveryMan = $this->findVendorDeliveryMan(id: $id);
        $orders = $this->orderService->getList(
            searchValue: $searchValue,
            dataLimit: getWebConfig(name: 'pagination_limit'),
            page: $request['page'],
            filters: [
                'delivery_man_id' => $id,
                OrderService::FILTER_DELIVERYMAN_SELLER_ID => auth('seller')->id(),
            ],
            sortBy: OrderService::SORT_NEWEST,
        );

        return view('vendor-views.delivery-man.wallet.order-history', compact('deliveryMan', 'orders', 'searchValue'));
    }

    public function getOrderStatusHistory(string|int $order): View
    {
        $sellerOrder = $this->orderService->findForSeller(id: $order, sellerId: (int) auth('seller')->id());
        abort_if($sellerOrder === null, 404);

        $histories = $this->orderStatusHistoryService->getList(filters: ['order_id' => $sellerOrder['id']]);

        return view('vendor-views.delivery-man.wallet._order-status-history', compact('histories'));
    }

    public function getEarningListView(Request $request, string|int $id): RedirectResponse|View
    {
        $searchValue = $request['search'];
        $deliveryMan = $this->findVendorDeliveryMan(id: $id);
        $orders = $this->orderService->getList(
            searchValue: $searchValue,
            dataLimit: getWebConfig(name: 'pagination_limit'),
            page: $request['page'],
            filters: [
                'delivery_man_id' => $id,
                'seller_id' => auth('seller')->id(),
                'order_status' => OrderService::STATUS_DELIVERED,
            ],
        );
        $balances = $this->deliverymanWalletService->getBalanceSummary(deliverymanId: (int) $deliveryMan['id']);

        return view('vendor-views.delivery-man.wallet.earning', [
            'deliveryMan' => $deliveryMan,
            'orders' => $orders,
            'totalEarn' => $balances['total_earn'],
            'withdrawableBalance' => $balances['withdrawable_balance'],
            'searchValue' => $searchValue,
        ]);
    }

    public function getCashCollectView(Request $request, string|int $id): View
    {
        $deliveryMan = $this->findVendorDeliveryMan(id: $id);
        $transactions = $this->deliveryManTransactionService->getList(
            dataLimit: getWebConfig(name: 'pagination_limit'),
            page: $request['page'],
            filters: [
                'delivery_man_id' => $deliveryMan['id'],
                'transaction_type' => self::TRANSACTION_TYPE_CASH_IN_HAND,
            ],
            sortBy: DeliveryManTransactionService::SORT_LATEST,
        );

        return view('vendor-views.delivery-man.wallet.cash-collect', [
            'deliveryMan' => $deliveryMan,
            'balances' => $this->deliverymanWalletService->getBalanceSummary(deliverymanId: (int) $deliveryMan['id']),
            'transactions' => $transactions,
            'idempotencyKey' => (string) Str::uuid(),
        ]);
    }

    public function collectCash(WalletRequest $request, string|int $id): RedirectResponse
    {
        $deliveryMan = $this->deliveryManService->findBy(params: [
            'seller_id' => auth('seller')->id(),
            'id' => $id,
        ]);

        if (empty($deliveryMan)) {
            ToastMagic::warning(translate('Delivery man not found'));

            return redirect()->back();
        }

        $amount = $this->deliverymanWalletService->cashToCollect(deliverymanId: (int) $id, requestedAmount: (float) ($request['amount'] ?? 0));

        if ($amount === null) {
            ToastMagic::warning(translate('Receive amount cannot be more than collectable cash'));

            return redirect()->back();
        }

        $sellerId = (int) auth('seller')->id();

        $isCollected = DB::transaction(function () use ($id, $amount, $sellerId): bool {
            if (! $this->deliverymanWalletService->deductCashInHand(deliverymanId: (int) $id, amount: (float) $amount)) {
                return false;
            }

            $this->deliveryManTransactionService->recordCashCollection(
                deliveryManId: (int) $id,
                collectorId: $sellerId,
                collectorType: self::USER_TYPE_SELLER,
                amount: (float) $amount,
            );
            $this->vendorWalletService->addCollectedCash(sellerId: $sellerId, amount: $amount);
            $this->settleEarningsAgainstHeldCash(deliveryManId: (int) $id, sellerId: $sellerId);

            return true;
        });

        if (! $isCollected) {
            ToastMagic::error(translate('Failed to receive amount').'!');

            return back();
        }

        if (! empty($deliveryMan['fcm_token'])) {
            CashCollectEvent::dispatch('cash_collect_by_seller_message', 'delivery_man', $deliveryMan['app_language'] ?? getDefaultLanguage(), $amount, $deliveryMan['fcm_token']);
        }

        ToastMagic::success(translate('Amount received successfully').'!');

        return back();
    }

    private function settleEarningsAgainstHeldCash(int $deliveryManId, int $sellerId): void
    {
        $settledAmount = $this->deliverymanWalletService->settleEarningsAgainstHeldCash(deliverymanId: $deliveryManId);

        if ($settledAmount !== null) {
            $this->deliveryManTransactionService->recordEarningSettlement(deliveryManId: $deliveryManId, settlerId: $sellerId, settlerType: DeliveryManTransactionService::USER_TYPE_SELLER, amount: $settledAmount);
        }
    }

    private function findVendorDeliveryMan(string|int $id): Model
    {
        $deliveryMan = $this->deliveryManService->findBy(
            params: ['seller_id' => auth('seller')->id(), 'id' => $id],
            relations: ['wallet'],
        );

        abort_if($deliveryMan === null, 404);

        return $deliveryMan;
    }
}
