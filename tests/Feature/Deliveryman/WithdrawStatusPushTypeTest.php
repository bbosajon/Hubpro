<?php

namespace Tests\Feature\Deliveryman;

use App\Enums\NotificationUserType;
use App\Services\New\PushNotificationService;
use App\Services\New\WithdrawRequestService;
use App\Traits\PushNotificationTrait;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class WithdrawStatusPushTypeTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const WITHDRAW_KEY = 'withdraw_request_status_message';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    /** @return array<string, array{int, string}> */
    public static function deliveryManStatusProvider(): array
    {
        return [
            'approved' => [WithdrawRequestService::APPROVAL_APPROVED, 'wallet_withdraw_approved'],
            'denied by the admin panel' => [WithdrawRequestService::APPROVAL_DENIED, 'wallet_withdraw_denied'],
            'denied by the vendor app' => [0, 'wallet_withdraw_denied'],
        ];
    }

    #[DataProvider('deliveryManStatusProvider')]
    public function test_a_delivery_man_withdraw_push_names_its_outcome_in_the_type(int $status, string $expectedType): void
    {
        $data = $this->sendWithdrawStatus(userType: NotificationUserType::DELIVERY_MAN, status: $status);

        $this->assertSame($expectedType, $data['type']);
        $this->assertSame(self::WITHDRAW_KEY, $data['message_key']);
    }

    public function test_a_vendor_withdraw_push_keeps_the_wallet_withdraw_type(): void
    {
        foreach ([WithdrawRequestService::APPROVAL_APPROVED, WithdrawRequestService::APPROVAL_DENIED] as $status) {
            $data = $this->sendWithdrawStatus(userType: NotificationUserType::SELLER, status: $status);

            $this->assertSame('wallet_withdraw', $data['type']);
        }
    }

    /** @return array<string, string> */
    private function sendWithdrawStatus(string $userType, int $status): array
    {
        DB::table('notification_messages')->where(['user_type' => $userType, 'key' => self::WITHDRAW_KEY])->delete();
        DB::table('notification_messages')->insert([
            'business_module' => PushNotificationService::MODULE_COMMON,
            'user_type' => $userType,
            'key' => self::WITHDRAW_KEY,
            'message' => 'Withdraw request status changed',
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sender = new class
        {
            use PushNotificationTrait;

            public array $posted = [];

            public function send(string $userType, int $status): void
            {
                $this->withdrawStatusUpdateNotification(key: 'withdraw_request_status_message', type: $userType, lang: 'en', status: $status, fcmToken: 'device-token');
            }

            protected function sendPushMessageOrFail(array $message): void
            {
                $this->posted[] = $message;
            }
        };

        $sender->send(userType: $userType, status: $status);

        $this->assertCount(1, $sender->posted);

        return $sender->posted[0]['message']['data'];
    }
}
