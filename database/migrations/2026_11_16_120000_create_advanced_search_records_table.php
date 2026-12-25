<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('advanced_search_records')) {
            return;
        }

        Schema::create('advanced_search_records', function (Blueprint $table) {
            $table->id();
            $table->string('record_type', 40);
            $table->unsignedBigInteger('record_id');
            $table->string('business_module', 20)->default('common');
            $table->unsignedBigInteger('seller_id')->nullable();
            $table->string('title', 191)->default('');
            $table->text('search_text');
            $table->string('reference', 191)->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique(['record_type', 'record_id'], 'advanced_search_records_record_unique');
            $table->index(['record_type', 'seller_id'], 'advanced_search_records_seller_index');
            $table->index(['reference'], 'advanced_search_records_reference_index');
            $table->index(['title'], 'advanced_search_records_title_index');
            $table->fullText(['search_text'], 'advanced_search_records_search_text_fulltext');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('advanced_search_records');
    }
};
