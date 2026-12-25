<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('refund_requests') || Schema::hasColumn('refund_requests', 'platform_coupon_share')) {
            return;
        }

        Schema::table('refund_requests', function (Blueprint $table) {
            $table->decimal('platform_coupon_share', 30, 12)->nullable()->after('admin_commission_share');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('refund_requests', 'platform_coupon_share')) {
            return;
        }

        Schema::table('refund_requests', function (Blueprint $table) {
            $table->dropColumn('platform_coupon_share');
        });
    }
};
