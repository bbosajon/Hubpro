<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_options', function (Blueprint $table) {
            $table->id();
            $table->string('name');                        // e.g. "Instant Delivery"
            $table->string('description')->nullable();     // e.g. "Same day delivery"
            $table->decimal('cost', 24, 6)->default(0);   // delivery fee
            $table->unsignedSmallInteger('processing_hours')->default(0); // hours to prepare before dispatch
            $table->unsignedSmallInteger('duration_days')->default(1);    // transit days after dispatch
            $table->time('cutoff_time')->default('23:59:00'); // order before this time for same-day processing
            $table->boolean('status')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_options');
    }
};
