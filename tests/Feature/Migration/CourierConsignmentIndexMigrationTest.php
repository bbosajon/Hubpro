<?php

namespace Tests\Feature\Migration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CourierConsignmentIndexMigrationTest extends TestCase
{
    private const THROWAWAY_PREFIX = 'regen_dump_courier_index_';

    private const CONNECTION = 'courier_consignment_index';

    private const MIGRATION = 'Modules/Courier/database/migrations/2026_08_10_100010_scope_courier_shipment_consignment_uniqueness.php';

    private string $database;

    private string $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalConnection = (string) config('database.default');
        $this->database = self::THROWAWAY_PREFIX.getmypid().'_'.bin2hex(random_bytes(3));

        DB::statement("CREATE DATABASE `{$this->database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        config([
            'database.connections.'.self::CONNECTION => array_merge(config('database.connections.'.$this->originalConnection), ['database' => $this->database]),
            'database.default' => self::CONNECTION,
        ]);
    }

    protected function tearDown(): void
    {
        DB::purge(self::CONNECTION);
        config(['database.default' => $this->originalConnection]);
        DB::statement("DROP DATABASE IF EXISTS `{$this->database}`");

        parent::tearDown();
    }

    public function test_up_converts_a_myisam_courier_table_to_innodb_before_adding_the_composite_index(): void
    {
        $this->createShipmentsTable(engine: 'MyISAM', uniqueKey: '');

        $this->runMigration();

        $this->assertSame('INNODB', $this->engineOf(table: 'courier_shipments'));
        $this->assertTrue(Schema::hasIndex('courier_shipments', 'courier_shipments_provider_consignment_id_index'));
        $this->assertFalse(Schema::hasIndex('courier_shipments', ['provider', 'consignment_id'], 'unique'));
    }

    public function test_up_replaces_the_unique_key_with_a_plain_index(): void
    {
        $this->createShipmentsTable(engine: 'InnoDB', uniqueKey: ', UNIQUE KEY `courier_shipments_provider_consignment_id_unique` (`provider`, `consignment_id`)');

        $this->runMigration();

        $this->assertTrue(Schema::hasIndex('courier_shipments', 'courier_shipments_provider_consignment_id_index'));
        $this->assertFalse(Schema::hasIndex('courier_shipments', ['provider', 'consignment_id'], 'unique'));
    }

    public function test_up_is_a_no_op_when_the_index_already_exists(): void
    {
        $this->createShipmentsTable(engine: 'InnoDB', uniqueKey: ', KEY `courier_shipments_provider_consignment_id_index` (`provider`, `consignment_id`)');

        $this->runMigration();

        $this->assertTrue(Schema::hasIndex('courier_shipments', 'courier_shipments_provider_consignment_id_index'));
    }

    private function createShipmentsTable(string $engine, string $uniqueKey): void
    {
        DB::statement("CREATE TABLE `courier_shipments` (
            `id` bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `provider` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
            `consignment_id` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL
            {$uniqueKey}
        ) ENGINE={$engine} DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private function runMigration(): void
    {
        (require base_path(self::MIGRATION))->up();
    }

    private function engineOf(string $table): string
    {
        return strtoupper((string) DB::table('information_schema.tables')
            ->where('table_schema', $this->database)
            ->where('table_name', $table)
            ->value('engine'));
    }
}
