<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('vendor_commission_due_payments')) {
            return;
        }

        Schema::create('vendor_commission_due_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id');
            $table->decimal('amount', 30, 12)->default(0);
            $table->decimal('order_commission_amount', 30, 12)->default(0);
            $table->decimal('auction_commission_amount', 30, 12)->default(0);
            $table->decimal('credited_amount', 30, 12)->default(0);
            $table->string('payment_method', 50);
            $table->text('payment_info')->nullable();
            $table->string('payment_status', 20);
            $table->string('reference', 100)->nullable()->unique();
            $table->string('transaction_ref', 191)->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index(['seller_id', 'payment_status'], 'vcdp_seller_status_idx');
            $table->index(['payment_status', 'id'], 'vcdp_status_id_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_commission_due_payments');
    }
};
