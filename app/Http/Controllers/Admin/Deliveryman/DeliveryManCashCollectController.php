<?php

namespace App\Http\Controllers\Admin\Deliveryman;

use App\Enums\WebConfigKey;
use App\Events\CashCollectEvent;
use App\Http\Controllers\BaseController;
use App\Http\Requests\Admin\DeliveryMan\CashCollectRequest;
use App\Services\New\DeliveryManService;
use App\Services\New\DeliveryManTransactionService;
use App\Services\New\DeliverymanWalletService;
use App\Traits\PushNotificationTrait;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DeliveryManCashCollectController extends BaseController
{
    use PushNotificationTrait;

    public function __construct(
        private readonly DeliveryManService $deliveryManService,
        private readonly DeliverymanWalletService $deliverymanWalletService,
        private readonly DeliveryManTransactionService $deliveryManTransactionService,
    ) {}

    public function index(?Request $request, ?string $type = null): View|RedirectResponse
    {
        $deliveryMan = $this->inHouseDeliveryMan(id: $request['id'], relations: ['wallet']);

        if ($deliveryMan === null) {
            ToastMagic::error(translate('Delivery man not found'));

            return redirect()->route('admin.people.delivery-man.list');
        }

        $transactions = $this->deliveryManTransactionService->getList(
            dataLimit: getWebConfig(name: WebConfigKey::PAGINATION_LIMIT),
            page: $request['page'],
            filters: ['delivery_man_id' => $deliveryMan->id],
            sortBy: DeliveryManTransactionService::SORT_LATEST,
        );

        return view('admin-views.delivery-man.earning-statement.collect-cash', [
            'deliveryMan' => $deliveryMan,
            'balances' => $this->deliverymanWalletService->getBalanceSummary(deliverymanId: (int) $deliveryMan->id),
            'transactions' => $transactions,
            'idempotencyKey' => (string) Str::uuid(),
        ]);
    }

    public function getCashReceive(CashCollectRequest $request, $id): RedirectResponse
    {
        $deliveryMan = $this->inHouseDeliveryMan(id: $id);

        if ($deliveryMan === null) {
            ToastMagic::error(translate('Delivery man not found'));

            return back();
        }

        $id = $deliveryMan->id;
        $amount = $this->deliverymanWalletService->cashToCollect(deliverymanId: (int) $id, requestedAmount: (float) $request['amount']);
        if ($amount === null) {
            ToastMagic::warning(translate('Receive amount cannot be more than collectable cash'));

            return back();
        }

        $isCollected = DB::transaction(function () use ($id, $amount): bool {
            if (! $this->deliverymanWalletService->deductCashInHand(deliverymanId: (int) $id, amount: $amount)) {
                return false;
            }

            $this->deliveryManTransactionService->recordCashCollection(
                deliveryManId: (int) $id,
                collectorId: 0,
                collectorType: DeliveryManTransactionService::USER_TYPE_ADMIN,
                amount: $amount,
            );
            $this->settleEarningsAgainstHeldCash(deliveryManId: (int) $id, settlerId: 0, settlerType: DeliveryManTransactionService::USER_TYPE_ADMIN);

            return true;
        });

        if (! $isCollected) {
            ToastMagic::error(translate('Failed to receive amount'));

            return back();
        }

        if (! empty($deliveryMan['fcm_token'])) {
            CashCollectEvent::dispatch('cash_collect_by_admin_message', 'delivery_man', $deliveryMan['app_language'] ?? getDefaultLanguage(), currencyConverter(amount: $request['amount']), $deliveryMan['fcm_token']);
        }
        ToastMagic::success(translate('Amount received successfully'));

        return back();
    }

    private function settleEarningsAgainstHeldCash(int $deliveryManId, int $settlerId, string $settlerType): void
    {
        $settledAmount = $this->deliverymanWalletService->settleEarningsAgainstHeldCash(deliverymanId: $deliveryManId);

        if ($settledAmount !== null) {
            $this->deliveryManTransactionService->recordEarningSettlement(deliveryManId: $deliveryManId, settlerId: $settlerId, settlerType: $settlerType, amount: $settledAmount);
        }
    }

    private function inHouseDeliveryMan(mixed $id, array $relations = []): ?Model
    {
        return $this->deliveryManService->findBy(params: ['id' => (int) $id, 'seller_id' => DeliveryManService::SELLER_ADMIN], relations: $relations);
    }
}
