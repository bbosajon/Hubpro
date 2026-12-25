<?php

namespace Tests\Feature\Chatting;

use App\Events\ChattingEvent;
use App\Http\Controllers\Admin\ChattingController;
use App\Listeners\ChattingListener;
use App\Models\DeliveryMan;
use App\Services\New\ChattingService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\TestCase;

class AdminChatPushTest extends TestCase
{
    use DatabaseTransactions;

    private const PUSH_CLIENT_EMAIL = 'admin-chat-push@example.com';

    private const DEVICE_TOKEN = 'admin-chat-delivery-man-token';

    public function test_an_admin_chat_message_reaches_the_delivery_man_with_the_admin_thread_as_counterparty(): void
    {
        $this->givenPushCredentials();
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'projects/admin-chat/messages/1'], 200)]);
        DB::table('notification_messages')->where(['user_type' => 'delivery_man', 'key' => 'message_from_admin'])->update(['status' => 1]);

        app(ChattingListener::class)->handle(new ChattingEvent(
            key: 'message_from_admin',
            type: 'delivery_man',
            userData: new DeliveryMan(['fcm_token' => self::DEVICE_TOKEN, 'app_language' => 'en']),
            messageForm: $this->adminMessageSender(),
        ));

        Http::assertSent(fn (Request $request): bool => $request['message']['token'] === self::DEVICE_TOKEN
            && $request['message']['data']['counterparty_id'] === (string) ChattingService::ADMIN_THREAD_ID);
    }

    private function adminMessageSender(): object
    {
        $method = new ReflectionMethod(ChattingController::class, 'getMessageSender');

        return $method->invoke(app(ChattingController::class));
    }

    private function givenPushCredentials(): void
    {
        RequestMemo::forget(key: 'web-config:value:push_notification_key');
        RequestMemo::remember(key: 'web-config:value:push_notification_key', resolver: fn () => [
            'project_id' => 'admin-chat-push',
            'client_email' => self::PUSH_CLIENT_EMAIL,
            'private_key' => 'unused-because-the-access-token-is-cached',
        ]);

        Cache::put('fcm_access_token_'.md5(self::PUSH_CLIENT_EMAIL), 'admin-chat-access-token', 600);
    }
}
