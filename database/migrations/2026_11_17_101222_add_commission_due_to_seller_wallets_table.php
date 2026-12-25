<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('seller_wallets') || Schema::hasColumn('seller_wallets', 'commission_due')) {
            return;
        }

        Schema::table('seller_wallets', function (Blueprint $table) {
            $table->decimal('commission_due', 30, 12)->default(0)->after('commission_given');
        });

        if (Schema::hasTable('orders')) {
            $this->backfillCommissionDue();
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('seller_wallets', 'commission_due')) {
            return;
        }

        DB::table('seller_wallets')->update(['commission_given' => DB::raw('commission_given + commission_due')]);

        Schema::table('seller_wallets', function (Blueprint $table) {
            $table->dropColumn('commission_due');
        });
    }

    private function backfillCommissionDue(): void
    {
        $commissionKeptBySeller = DB::table('orders')
            ->where('order_status', 'delivered')
            ->where('seller_is', 'seller')
            ->where('payment_method', 'cash_on_delivery')
            ->where('shipping_responsibility', 'sellerwise_shipping')
            ->groupBy('seller_id')
            ->pluck(DB::raw('SUM(COALESCE(admin_commission, 0))'), 'seller_id');

        $cashCollectedBySeller = Schema::hasTable('vendor_cash_collections')
            ? DB::table('vendor_cash_collections')->groupBy('seller_id')->pluck(DB::raw('SUM(amount)'), 'seller_id')
            : collect();

        foreach ($commissionKeptBySeller as $sellerId => $commissionKept) {
            $commissionDue = max(0, (float) $commissionKept - (float) ($cashCollectedBySeller[$sellerId] ?? 0));

            if ($commissionDue <= 0) {
                continue;
            }

            DB::table('seller_wallets')->where('seller_id', $sellerId)->update([
                'commission_due' => $commissionDue,
                'commission_given' => DB::raw('GREATEST(commission_given - '.$commissionDue.', 0)'),
            ]);
        }
    }
};
