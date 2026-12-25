<?php

namespace App\Http\Controllers\RestAPI\v6\Vendor;

use App\Contracts\AuctionAccountSummaryProvider;
use App\Enums\BusinessModule;
use App\Events\VendorCommissionDuePayableRequestedEvent;
use App\Http\Controllers\RestAPI\v6\BaseApiController;
use App\Http\Resources\V6\Vendor\WalletResource;
use App\Services\New\CurrencyService;
use App\Services\New\DuePaymentOptionsBuilder;
use App\Services\New\VendorCommissionDuePaymentService;
use App\Services\New\VendorWalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\ApiPlayground\app\Attributes\ApiDoc;

class WalletController extends BaseApiController
{
    public function __construct(
        private readonly VendorWalletService $vendorWalletService,
        private readonly AuctionAccountSummaryProvider $auctionAccountSummaryProvider,
        private readonly DuePaymentOptionsBuilder $duePaymentOptionsBuilder,
        private readonly VendorCommissionDuePaymentService $vendorCommissionDuePaymentService,
        private readonly CurrencyService $currencyService,
    ) {}

    #[ApiDoc(
        summary: 'The vendor wallet card of the Withdraw page',
        description: 'The same figures as the wallet card on the vendor panel Withdraw page. commission_due is the total commission the vendor owes (retail and wholesale cash on delivery orders it shipped and collected itself, plus auction commission); show it as one Total Commission Due card. commission_due_payment says whether that total can be paid now: total_due is the exact amount POST seller/wallet/pay-commission-due charges, can_pay is false while nothing is due or an offline payment waits for approval (is_in_review), can_pay_from_balance and can_adjust_from_balance are true only when the withdrawable balance plus the auction balance covers the whole total; then show one Wallet Adjustment button in place of Pay Commission Due (disabled while is_in_review) that calls POST seller/wallet/pay-commission-due with payment_method wallet, which first moves the auction balance (paying auction commission from it) and then pays the rest from the withdrawable balance; balance_after_adjustment is the withdrawable balance left afterwards (null when the balance does not cover the due). payment_options lists the gateways and offline methods. withdraw_action is pay_due while auction commission is due, then wallet_adjustment while an auction balance remains, then pay_due while retail or wholesale commission is due, then withdraw when the withdrawable balance is above 0, else none; any commission due locks withdraw until it is paid. auction_wallet is null when the Auction wallet is not shown for this vendor. Money is the plain stored amount: the app adds the currency.',
        tag: 'Wallet (Vendor)',
        status: [401, 403],
        guard: 'seller',
    )]
    public function getWallet(Request $request): JsonResponse
    {
        $sellerId = (int) $request->attributes->get('seller')->id;
        $auctionWallet = $this->auctionAccountSummaryProvider->vendorWallet(sellerId: $sellerId);
        $commissionDuePayable = new VendorCommissionDuePayableRequestedEvent(sellerId: $sellerId);
        event($commissionDuePayable);

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: ['data' => new WalletResource([
                'summary' => $this->vendorWalletService->getSummary(
                    sellerId: $sellerId,
                    auctionWallet: $auctionWallet,
                    payableCommissionDue: $commissionDuePayable->totalDue(),
                    isCommissionDuePaymentInReview: $commissionDuePayable->isPaymentInReview,
                ),
                'commissionDuePaymentOptions' => $this->vendorCommissionDuePaymentService->withGatewayCurrencySupport(
                    paymentOptions: $this->duePaymentOptionsBuilder->build(),
                    currentCurrencyCode: $request['current_currency_code'],
                    defaultCurrencyCode: $this->currencyService->find(id: getWebConfig(name: 'system_default_currency'))?->code,
                ),
                'auctionWallet' => $auctionWallet,
                'businessModules' => $this->walletBusinessModules(),
            ])],
        );
    }

    private function walletBusinessModules(): array
    {
        $modules = [['key' => BusinessModule::RETAIL, 'label' => translate('Retail')]];

        if (businessModuleManager()->isAvailableInPanel(BusinessModule::WHOLESALE)) {
            $modules[] = ['key' => BusinessModule::WHOLESALE, 'label' => translate('Wholesale')];
        }

        if (businessModuleManager()->isAvailableInPanel(BusinessModule::AUCTION)) {
            $modules[] = ['key' => BusinessModule::AUCTION, 'label' => translate('Auction')];
        }

        return $modules;
    }
}
