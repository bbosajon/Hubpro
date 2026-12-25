<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SCOPE = [
        'business_module' => 'retail',
        'user_type' => 'delivery_man',
        'key' => 'new_order_assigned_message',
    ];

    private const MESSAGE = 'New order {orderId} has been assigned to you';

    private const PLACEHOLDER_LESS_DEFAULTS = ['', 'customize your new order assigned message message'];

    public function up(): void
    {
        if (! Schema::hasColumn('notification_messages', 'business_module')) {
            return;
        }

        DB::table('notification_messages')
            ->where(self::SCOPE)
            ->where(fn ($message) => $message
                ->whereNull('message')
                ->orWhereIn(DB::raw('trim(message)'), self::PLACEHOLDER_LESS_DEFAULTS))
            ->update(['message' => self::MESSAGE]);
    }

    public function down(): void {}
};
