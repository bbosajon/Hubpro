<?php

use App\Observers\Ledger\OrderLedgerObserver;
use App\Services\New\OrderService;
use App\Services\New\ShopService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ledger_journals') || ! config('ledger.enabled', true)) {
            return;
        }

        $shopIds = app(ShopService::class)->getShopIdsByOwner();
        $observer = app(OrderLedgerObserver::class);

        app(OrderService::class)->chunkDeliveredOrdersWithoutDeliveryHistoryForLedger(
            callback: fn (Collection $orders) => $orders->each(fn (Model $order) => $observer->recordDeliveryRedate(order: $order, shopIds: $shopIds)),
        );
    }

    public function down(): void {}
};
