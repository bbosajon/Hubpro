<?php

namespace App\Providers;

use App\Models\LoyaltyPointTransaction;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\VendorCashCollection;
use App\Models\VendorCommissionDuePayment;
use App\Models\WithdrawRequest;
use App\Observers\Ledger\LoyaltyPointTransactionLedgerObserver;
use App\Observers\Ledger\OrderLedgerObserver;
use App\Observers\Ledger\RefundRequestLedgerObserver;
use App\Observers\Ledger\VendorCashCollectionLedgerObserver;
use App\Observers\Ledger\VendorCommissionDuePaymentLedgerObserver;
use App\Observers\Ledger\WithdrawRequestLedgerObserver;
use Illuminate\Support\ServiceProvider;

class LedgerObserverServiceProvider extends ServiceProvider
{
    private const OBSERVERS = [
        Order::class => OrderLedgerObserver::class,
        RefundRequest::class => RefundRequestLedgerObserver::class,
        WithdrawRequest::class => WithdrawRequestLedgerObserver::class,
        LoyaltyPointTransaction::class => LoyaltyPointTransactionLedgerObserver::class,
        VendorCashCollection::class => VendorCashCollectionLedgerObserver::class,
        VendorCommissionDuePayment::class => VendorCommissionDuePaymentLedgerObserver::class,
    ];

    public function boot(): void
    {
        foreach (self::OBSERVERS as $model => $observer) {
            $model::observe($observer);
        }
    }
}
