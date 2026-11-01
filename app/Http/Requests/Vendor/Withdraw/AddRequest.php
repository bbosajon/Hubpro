<?php

namespace App\Http\Requests\Vendor\Withdraw;

use App\Contracts\AuctionAccountSummaryProvider;
use App\Http\Requests\BaseRequest;
use App\Services\PaymentMethods\AirtelMoneyClient;
use App\Services\New\VendorWalletService;
use App\Services\New\WithdrawalMethodService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Validator;

class AddRequest extends BaseRequest
{
    private ?Model $payableWithdrawalMethod = null;

    private bool $isPayableWithdrawalMethodResolved = false;

    public function __construct(
        private readonly WithdrawalMethodService $withdrawalMethodService,
        private readonly AuctionAccountSummaryProvider $auctionAccountSummaryProvider,
        private readonly VendorWalletService $vendorWalletService,
    ) {
        parent::__construct();
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('withdraw_method') && $this->has('withdraw_method_id')) {
            $this->merge(['withdraw_method' => $this['withdraw_method_id']]);
        }
    }

    public function rules(): array
    {
        return [
            'withdraw_method' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'withdraw_method.required' => translate('Choose a withdrawal method'),
            'withdraw_method.integer' => translate('This withdrawal method is not available'),
            'amount.required' => translate('The amount is required'),
            'amount.numeric' => translate('The amount must be a number'),
            'amount.gt' => translate('Amount must be greater than zero'),
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                if ($this->payableWithdrawalMethod()?->method_name !== 'Airtel Money Uganda') {
                    return;
                }

                $phone = $this->input('method_info.phone');
                if (! is_string($phone) || AirtelMoneyClient::normalizeUgandaMsisdn($phone) === null) {
                    $validator->errors()->add('method_info.phone', translate('Enter a valid Uganda Airtel Money phone number.'));
                }
            },
            function (Validator $validator): void {
                if ($validator->errors()->has('withdraw_method')) {
                    return;
                }

                if ($this->payableWithdrawalMethod() === null) {
                    $validator->errors()->add('withdraw_method', translate('This withdrawal method is not available'));
                }
            },
            function (Validator $validator): void {
                $sellerId = $this->resolvedSellerId();

                if ($sellerId === null) {
                    return;
                }

                if ($this->auctionAccountSummaryProvider->hasUnsettledVendorWallet(sellerId: $sellerId)) {
                    $validator->errors()->add('amount', translate('Pay the commission due and finish the wallet adjustment before you withdraw'));

                    return;
                }

                if ($this->vendorWalletService->hasCommissionDue(sellerId: $sellerId)) {
                    $validator->errors()->add('amount', translate('Pay the commission due before you withdraw'));
                }
            },
        ];
    }

    private function resolvedSellerId(): ?int
    {
        $sellerId = $this->attributes->get('seller')?->id ?? auth('seller')->id();

        return $sellerId === null ? null : (int) $sellerId;
    }

    public function payableWithdrawalMethod(): ?Model
    {
        if (! $this->isPayableWithdrawalMethodResolved) {
            $this->payableWithdrawalMethod = $this->withdrawalMethodService->findPayableBy(
                id: $this['withdraw_method'],
                userType: WithdrawalMethodService::USER_TYPE_VENDOR,
            );
            $this->isPayableWithdrawalMethodResolved = true;
        }

        return $this->payableWithdrawalMethod;
    }
}
