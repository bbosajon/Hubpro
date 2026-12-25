<?php

namespace Tests\Feature\Deliveryman;

use App\Services\New\PushNotificationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class NewOrderAssignedMessageDefaultTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const KEY = 'new_order_assigned_message';

    private const DEFAULT_MESSAGE = 'New order {orderId} has been assigned to you';

    private const MIGRATION = 'database/migrations/2026_11_15_131310_set_delivery_man_new_order_assigned_message_default.php';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_a_missing_delivery_man_assign_message_is_created_with_the_order_id_placeholder(): void
    {
        $this->assertSame(self::DEFAULT_MESSAGE, app(PushNotificationService::class)->getDefaultMessage(key: self::KEY));
        $this->assertSame('customize your expected delivery date message', app(PushNotificationService::class)->getDefaultMessage(key: 'expected_delivery_date'));
    }

    public function test_the_install_dump_ships_the_retail_delivery_man_assign_message_with_the_order_id(): void
    {
        $dump = file_get_contents(base_path('installation/backup/database.sql'));

        $this->assertStringContainsString("(25, 'retail', 'delivery_man', 'new_order_assigned_message', '".self::DEFAULT_MESSAGE."', 1,", $dump);
        $this->assertStringContainsString("'2026_11_15_131310_set_delivery_man_new_order_assigned_message_default'", $dump);
    }

    public static function placeholderLessDefaults(): array
    {
        return [
            'empty install default' => [''],
            'null' => [null],
            'generated default' => ['customize your new order assigned message message'],
        ];
    }

    #[DataProvider('placeholderLessDefaults')]
    public function test_the_update_replaces_a_placeholder_less_default(?string $storedMessage): void
    {
        $retailId = $this->putMessage(businessModule: 'retail', message: $storedMessage, status: 0);

        $this->runMigration();

        $row = DB::table('notification_messages')->where('id', $retailId)->first();
        $this->assertSame(self::DEFAULT_MESSAGE, $row->message);
        $this->assertSame(0, (int) $row->status);
    }

    public function test_the_update_keeps_an_admin_text_and_other_modules(): void
    {
        $retailId = $this->putMessage(businessModule: 'retail', message: 'Deliveryman assign', status: 1);
        $wholesaleId = $this->putMessage(businessModule: 'wholesale', message: '', status: 1);

        $this->runMigration();

        $this->assertSame('Deliveryman assign', DB::table('notification_messages')->where('id', $retailId)->value('message'));
        $this->assertSame('', DB::table('notification_messages')->where('id', $wholesaleId)->value('message'));
    }

    private function putMessage(string $businessModule, ?string $message, int $status): int
    {
        $scope = ['business_module' => $businessModule, 'user_type' => 'delivery_man', 'key' => self::KEY];
        DB::table('notification_messages')->where($scope)->delete();

        return (int) DB::table('notification_messages')->insertGetId([
            ...$scope,
            'message' => $message,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function runMigration(): void
    {
        (require base_path(self::MIGRATION))->up();
    }
}
