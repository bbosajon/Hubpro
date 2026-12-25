<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'order_discount_daily_summaries';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->date('summary_date');
            $table->string('business_module', 64);
            $table->string('seller_is', 32);
            $table->string('order_status', 32);
            $table->string('discount_kind', 16);
            $table->unsignedInteger('order_count')->default(0);
            $table->decimal('discount', 30, 12)->default(0);
            $table->decimal('sales', 30, 12)->default(0);
            $table->timestamps();

            $table->unique(['summary_date', 'business_module', 'seller_is', 'order_status', 'discount_kind'], 'order_discount_daily_summaries_dimensions_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
