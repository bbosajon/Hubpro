<?php

namespace Tests\Feature\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TestDatabasePushCredentialsTest extends TestCase
{
    public static function pushCredentialDatabases(): array
    {
        return array_combine(get_push_credential_test_databases(), array_map(fn (string $database): array => [$database], get_push_credential_test_databases()));
    }

    #[DataProvider('pushCredentialDatabases')]
    public function test_the_test_database_holds_no_usable_firebase_service_account(string $database): void
    {
        $mysqli = connect_contract_test_server();
        $hasSettings = (bool) $mysqli->query("SELECT 1 FROM information_schema.tables WHERE table_schema = '".$mysqli->real_escape_string($database)."' AND table_name = 'business_settings' LIMIT 1")->num_rows;

        if (! $hasSettings) {
            $mysqli->close();
            $this->markTestSkipped("Test database {$database} is not imported.");
        }

        $value = $mysqli->query('SELECT value FROM `'.str_replace('`', '', $database)."`.business_settings WHERE type = 'push_notification_key'")->fetch_column();
        $mysqli->close();

        $serviceAccount = json_decode((string) $value, true);

        $this->assertSame(TEST_PUSH_NOTIFICATION_KEY_PLACEHOLDER, $value);
        $this->assertEmpty(is_array($serviceAccount) ? ($serviceAccount['private_key'] ?? null) : null, 'A test run with a real Firebase key sends live push notifications to every subscribed browser and device.');
    }
}
