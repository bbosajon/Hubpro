<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('sellers', 'wholesale_stock_limit')) {
            return;
        }

        Schema::table('sellers', function (Blueprint $table): void {
            $table->integer('wholesale_stock_limit')->default(0)->after('stock_limit');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('sellers', 'wholesale_stock_limit')) {
            return;
        }

        Schema::table('sellers', function (Blueprint $table): void {
            $table->dropColumn('wholesale_stock_limit');
        });
    }
};
