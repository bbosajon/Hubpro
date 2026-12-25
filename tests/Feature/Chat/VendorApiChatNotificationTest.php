<?php

namespace Tests\Feature\Chat;

use App\Enums\NotificationUserType;
use App\Events\ChattingEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class VendorApiChatNotificationTest extends ContractTestCase
{
    use SeedsMobileAuth;

    #[Test]
    public function a_seller_app_message_to_its_delivery_man_is_pushed_to_the_delivery_man(): void
    {
        Event::fake([ChattingEvent::class]);
        $seller = $this->seedApiSeller(['auth_token' => 'contractv6sellerchat'.str_pad((string) random_int(1, 99999999), 16, '0', STR_PAD_LEFT)]);
        $deliveryManId = (int) DB::table('delivery_men')->insertGetId([
            'seller_id' => $seller['id'],
            'f_name' => 'Chat',
            'l_name' => 'Rider',
            'phone' => '+1700'.random_int(1000000, 9999999),
            'password' => bcrypt('unused'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson(
            $this->url("api/v6/seller/chats/delivery-man/{$deliveryManId}/messages"),
            ['message' => 'Pick up order 1001 today'],
            $this->bearer($seller['token']) + ['lang' => 'en'],
        )->assertCreated();

        Event::assertDispatched(ChattingEvent::class, fn (ChattingEvent $event): bool => $event->type === NotificationUserType::DELIVERY_MAN
            && (int) $event->userData->id === $deliveryManId);
    }
}
