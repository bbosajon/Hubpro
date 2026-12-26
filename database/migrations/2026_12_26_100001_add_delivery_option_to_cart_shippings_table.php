<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cart_shippings', function (Blueprint $table) {
            $table->unsignedBigInteger('delivery_option_id')->nullable()->after('shipping_method_id');
        });
    }

    public function down(): void
    {
        Schema::table('cart_shippings', function (Blueprint $table) {
            $table->dropColumn('delivery_option_id');
        });
    }
};
