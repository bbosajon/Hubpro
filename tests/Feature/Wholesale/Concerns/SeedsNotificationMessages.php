<?php

namespace Tests\Feature\Wholesale\Concerns;

use App\Models\NotificationMessage;
use Illuminate\Support\Facades\DB;

trait SeedsNotificationMessages
{
    protected function putNotificationMessage(string $businessModule, string $userType, string $key, string $message): void
    {
        $identity = ['business_module' => $businessModule, 'user_type' => $userType, 'key' => $key];

        DB::table('notification_messages')->updateOrInsert(
            $identity,
            ['message' => $message, 'status' => 1, 'updated_at' => now(), 'created_at' => now()],
        );

        DB::table('translations')
            ->where('translationable_type', NotificationMessage::class)
            ->whereIn('translationable_id', DB::table('notification_messages')->where($identity)->pluck('id'))
            ->delete();
    }
}
