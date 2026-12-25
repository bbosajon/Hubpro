<?php

namespace App\Http\Resources\V6\Vendor;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WalletResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $summary = $this->resource['summary'];
        $auctionWallet = $this->resource['auctionWallet'];

        return [
            'business_modules' => $this->resource['businessModules'],
            'withdrawable_balance' => $summary['withdrawableBalance'],
            'pending_withdraw' => $summary['pendingWithdraw'],
            'withdrawn' => $summary['withdrawn'],
            'collected_cash' => $summary['collectedCash'],
            'commission_total' => $summary['commissionTotal'],
            'commission_given' => $summary['commissionGiven'],
            'commission_due' => $summary['commissionDue'],
            'delivery_charge_earned' => $summary['deliveryChargeEarned'],
            'total_tax_collected' => $summary['totalTaxCollected'],
            'is_withdraw_locked' => $summary['isWithdrawLocked'],
            'withdraw_action' => $summary['withdrawAction'],
            'commission_due_payment' => [
                'total_due' => $summary['payableCommissionDue'],
                'can_pay' => $summary['canPayCommissionDue'],
                'can_pay_from_balance' => $summary['canPayCommissionDueFromBalance'],
                'can_adjust_from_balance' => $summary['canPayCommissionDueFromBalance'],
                'balance_after_adjustment' => $summary['balanceAfterAdjustment'],
                'is_in_review' => $summary['isCommissionDuePaymentInReview'],
                'payment_options' => $this->resource['commissionDuePaymentOptions'],
            ],
            'auction_wallet' => $auctionWallet === null ? null : [
                'auction_balance' => (float) $auctionWallet['auction_balance'],
                'commission_due' => (float) $auctionWallet['commission_due'],
                'adjustment_preview' => [
                    'commission_deducted' => (float) $auctionWallet['adjustment']['commission_deducted'],
                    'moved_to_withdrawable' => (float) $auctionWallet['adjustment']['moved_to_withdrawable'],
                    'remaining_due' => (float) $auctionWallet['adjustment']['remaining_due'],
                ],
                'is_due_payment_in_review' => (bool) $auctionWallet['is_due_payment_in_review'],
                'can_pay_due_from_withdrawable_balance' => $summary['withdrawableBalance'] > 0,
                'pay_due_from_withdrawable_balance_amount' => min($summary['withdrawableBalance'], (float) $auctionWallet['commission_due']),
                'due_payment_options' => $auctionWallet['due_payment_options'],
            ],
        ];
    }
}
