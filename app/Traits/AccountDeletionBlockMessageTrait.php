<?php

namespace App\Traits;

trait AccountDeletionBlockMessageTrait
{
    private function accountDeletionBlockMessage(string $blockingReason): string
    {
        return match ($blockingReason) {
            'response.account_delete_auction_active' => translate('Your account cannot be deleted right now. You have an active auction in progress. Please wait until it has fully completed before trying again.'),
            'response.account_delete_auction_claim_unpaid' => translate('Your account cannot be deleted right now. You have won an auction that has not been paid for yet. Please complete the claim payment first.'),
            'response.account_delete_auction_delivery_pending' => translate('Your account cannot be deleted right now. An auction item you won is still on the way. Please wait until the delivery has been completed.'),
            'response.account_delete_auction_fulfillment_pending' => translate('Your account cannot be deleted right now. An auction item you sold is still pending shipment. Please complete the delivery to the winner first.'),
            'response.account_delete_auction_commission_unsettled' => translate('Your account cannot be deleted right now. Admin commission on one of your auctions is still unsettled. Please clear the commission before deleting your account.'),
            'response.account_delete_auction_commission_in_review' => translate('Your account cannot be deleted right now. You have an auction commission payment that is still being reviewed. Please try again once it has been processed.'),
            'response.account_delete_auction_withdraw_pending' => translate('Your account cannot be deleted right now. You have an auction withdrawal request that is still pending. Please wait until it has been processed.'),
            'response.account_delete_auction_wallet_balance' => translate('Your account cannot be deleted right now. Your auction wallet still holds a balance. Adjust and withdraw it first.'),
            'response.account_delete_auction_payment_in_review' => translate('Your account cannot be deleted right now. One of your auction payments is still being reviewed by the admin. Please try again once it has been confirmed.'),
            default => (string) config($blockingReason.'.message'),
        };
    }
}
