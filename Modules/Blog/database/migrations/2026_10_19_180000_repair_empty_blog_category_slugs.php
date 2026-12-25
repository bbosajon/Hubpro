<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Modules\Blog\app\Services\New\BlogCategoryService;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('blog_categories', 'slug')) {
            app(BlogCategoryService::class)->repairSlugs();
        }
    }

    public function down(): void {}
};
