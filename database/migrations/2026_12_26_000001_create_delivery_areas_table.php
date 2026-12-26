<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_areas', function (Blueprint $table) {
            $table->id();
            $table->string('region');
            $table->string('name');
            // An empty fee means the option is not offered in that area
            $table->unsignedInteger('instant_fee')->nullable();
            $table->unsignedInteger('pickup_fee')->nullable();
            $table->unsignedInteger('door_fee')->nullable();
            $table->unsignedTinyInteger('pickup_days')->default(3);
            $table->unsignedTinyInteger('door_days')->default(3);
            $table->string('pickup_station')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
            $table->unique(['region', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_areas');
    }
};
