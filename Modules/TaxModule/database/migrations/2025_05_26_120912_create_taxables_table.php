<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('taxables', function (Blueprint $table) {
            $table->id();
            $table->string('taxable_type');
            $table->foreignId('taxable_id');
            $table->foreignId('tax_id');
            $table->foreignId('system_tax_setup_id');
            $table->timestamps();

        });
    }

    public function down()
    {
        Schema::dropIfExists('taxables');
    }
};
