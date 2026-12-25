<?php

use App\Traits\MigrationReplacementTrait;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    use MigrationReplacementTrait;

    private const ADD_PROMOTION_ATTRIBUTION = '2026_10_28_100000_add_promotion_attribution_to_order_details_table';

    private const DROP_FEATURE_DEALS = '2026_10_29_102848_drop_unused_feature_deals_table';

    private const ADD_UNAPPLIED_REASON = '2026_10_31_004140_add_unapplied_reason_to_payment_requests_table';

    private const ADD_UNAPPLIED_REFUND_COLUMNS = '2026_10_31_005117_add_unapplied_refund_columns_to_payment_requests_table';

    private const ADD_GATEWAY_REFERENCE = '2026_10_31_095045_add_gateway_reference_to_payment_requests_table';

    private const PROMOTION_COLUMNS = ['promotion_type', 'promotion_id', 'promotion_title', 'promotion_discount_type', 'deal_type', 'deal_id', 'deal_title'];

    private const PROMOTION_INDEX = 'order_details_promotion_index';

    private const DEAL_INDEX = 'order_details_deal_index';

    private const UNAPPLIED_REFUND_INDEX = 'payment_requests_unapplied_reason_refunded_at_index';

    private const GATEWAY_REFERENCE_UNIQUE = 'payment_requests_method_gateway_reference_unique';

    public function up(): void
    {
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_PROMOTION_ATTRIBUTION, step: fn () => $this->addPromotionAttributionColumns());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::DROP_FEATURE_DEALS, step: fn () => Schema::dropIfExists('feature_deals'));
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_UNAPPLIED_REASON, step: fn () => $this->addUnappliedReasonColumn());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_UNAPPLIED_REFUND_COLUMNS, step: fn () => $this->addUnappliedRefundColumns());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_GATEWAY_REFERENCE, step: fn () => $this->addGatewayReference());
    }

    public function down(): void
    {
        if (Schema::hasIndex('payment_requests', self::GATEWAY_REFERENCE_UNIQUE)) {
            Schema::table('payment_requests', fn (Blueprint $table) => $table->dropIndex(self::GATEWAY_REFERENCE_UNIQUE));
        }

        if (Schema::hasColumn('payment_requests', 'gateway_reference')) {
            Schema::table('payment_requests', fn (Blueprint $table) => $table->dropColumn('gateway_reference'));
        }

        if (Schema::hasIndex('payment_requests', self::UNAPPLIED_REFUND_INDEX)) {
            Schema::table('payment_requests', fn (Blueprint $table) => $table->dropIndex(self::UNAPPLIED_REFUND_INDEX));
        }

        if (Schema::hasColumn('payment_requests', 'unapplied_refunded_at')) {
            Schema::table('payment_requests', fn (Blueprint $table) => $table->dropColumn(['unapplied_refunded_at', 'unapplied_refunded_by', 'unapplied_refund_reference']));
        }

        if (Schema::hasColumn('payment_requests', 'unapplied_reason')) {
            Schema::table('payment_requests', fn (Blueprint $table) => $table->dropColumn('unapplied_reason'));
        }

        if (Schema::hasColumn('order_details', 'promotion_type')) {
            Schema::table('order_details', function (Blueprint $table) {
                $table->dropIndex(self::PROMOTION_INDEX);
                $table->dropIndex(self::DEAL_INDEX);
                $table->dropColumn(self::PROMOTION_COLUMNS);
            });
        }
    }

    private function addPromotionAttributionColumns(): void
    {
        if (Schema::hasColumn('order_details', 'promotion_type')) {
            return;
        }

        Schema::table('order_details', function (Blueprint $table) {
            $table->string('promotion_type', 30)->nullable()->after('campaign_id');
            $table->unsignedBigInteger('promotion_id')->nullable()->after('promotion_type');
            $table->string('promotion_title', 191)->nullable()->after('promotion_id');
            $table->string('promotion_discount_type', 30)->nullable()->after('promotion_title');
            $table->string('deal_type', 30)->nullable()->after('promotion_discount_type');
            $table->unsignedBigInteger('deal_id')->nullable()->after('deal_type');
            $table->string('deal_title', 191)->nullable()->after('deal_id');
            $table->index(['promotion_type', 'promotion_id'], self::PROMOTION_INDEX);
            $table->index(['deal_type', 'deal_id'], self::DEAL_INDEX);
        });
    }

    private function addUnappliedReasonColumn(): void
    {
        if (Schema::hasColumn('payment_requests', 'unapplied_reason')) {
            return;
        }

        Schema::table('payment_requests', fn (Blueprint $table) => $table->string('unapplied_reason', 50)->nullable()->after('payment_platform'));
    }

    private function addUnappliedRefundColumns(): void
    {
        if (! Schema::hasColumn('payment_requests', 'unapplied_refunded_at')) {
            Schema::table('payment_requests', function (Blueprint $table) {
                $table->timestamp('unapplied_refunded_at')->nullable()->after('unapplied_reason');
                $table->unsignedBigInteger('unapplied_refunded_by')->nullable()->after('unapplied_refunded_at');
                $table->string('unapplied_refund_reference', 191)->nullable()->after('unapplied_refunded_by');
            });
        }

        if (! Schema::hasIndex('payment_requests', self::UNAPPLIED_REFUND_INDEX)) {
            Schema::table('payment_requests', fn (Blueprint $table) => $table->index(['unapplied_reason', 'unapplied_refunded_at'], self::UNAPPLIED_REFUND_INDEX));
        }
    }

    private function addGatewayReference(): void
    {
        if (! Schema::hasColumn('payment_requests', 'gateway_reference')) {
            Schema::table('payment_requests', fn (Blueprint $table) => $table->string('gateway_reference', 191)->nullable()->after('transaction_id'));
        }

        if (! Schema::hasIndex('payment_requests', self::GATEWAY_REFERENCE_UNIQUE)) {
            Schema::table('payment_requests', fn (Blueprint $table) => $table->unique(['payment_method', 'gateway_reference'], self::GATEWAY_REFERENCE_UNIQUE));
        }
    }
};
