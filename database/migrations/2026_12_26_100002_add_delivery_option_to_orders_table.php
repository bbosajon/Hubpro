<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('delivery_option_id')->nullable()->after('delivery_type');
            $table->string('delivery_option_name')->nullable()->after('delivery_option_id');
            $table->decimal('delivery_option_cost', 24, 6)->default(0)->after('delivery_option_name');
            $table->dateTime('delivery_option_arrival_at')->nullable()->after('delivery_option_cost');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'delivery_option_id',
                'delivery_option_name',
                'delivery_option_cost',
                'delivery_option_arrival_at',
            ]);
        });
    }
};
