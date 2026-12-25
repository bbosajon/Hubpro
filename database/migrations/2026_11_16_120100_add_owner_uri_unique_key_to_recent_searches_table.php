<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const UNIQUE_KEY = 'recent_searches_owner_uri_unique';

    public function up(): void
    {
        if (! Schema::hasTable('recent_searches') || Schema::hasIndex('recent_searches', self::UNIQUE_KEY)) {
            return;
        }

        DB::statement('DELETE older FROM recent_searches older INNER JOIN recent_searches newer
            ON newer.user_type <=> older.user_type
            AND newer.user_id <=> older.user_id
            AND newer.route_uri <=> older.route_uri
            AND newer.id > older.id');

        Schema::table('recent_searches', function (Blueprint $table) {
            $table->unique(['user_type', 'user_id', 'route_uri'], self::UNIQUE_KEY);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('recent_searches') || ! Schema::hasIndex('recent_searches', self::UNIQUE_KEY)) {
            return;
        }

        Schema::table('recent_searches', function (Blueprint $table) {
            $table->dropUnique(self::UNIQUE_KEY);
        });
    }
};
