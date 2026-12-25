<?php

namespace Tests\Feature\Migration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Feature\Concerns\RunsMigrationSteps;
use Tests\TestCase;

class DeliveryManIdentityImageColumnMigrationTest extends TestCase
{
    use RunsMigrationSteps;

    private const THROWAWAY_PREFIX = 'regen_dump_identity_image_';

    private const CONNECTION = 'delivery_man_identity_image';

    private const MIGRATION = 'database/migrations/2026_10_27_095000_upgrade_passport_and_harden_auth_tokens.php';

    private const IMAGE_COUNT = 6;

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

        DB::statement('CREATE TABLE `delivery_men` (
            `id` bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `seller_id` bigint DEFAULT NULL,
            `identity_image` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    protected function tearDown(): void
    {
        DB::purge(self::CONNECTION);
        config(['database.default' => $this->originalConnection]);
        DB::statement("DROP DATABASE IF EXISTS `{$this->database}`");

        parent::tearDown();
    }

    public function test_up_lets_several_identity_images_be_stored_whole(): void
    {
        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'widenDeliveryManIdentityImage');

        $identityImages = $this->identityImagesJson();
        $id = DB::table('delivery_men')->insertGetId(['seller_id' => 0, 'identity_image' => $identityImages]);

        $this->assertGreaterThan(191, strlen($identityImages));
        $this->assertSame('text', Schema::getColumnType('delivery_men', 'identity_image'));
        $this->assertSame($identityImages, DB::table('delivery_men')->where('id', $id)->value('identity_image'));
    }

    public function test_down_restores_the_short_column(): void
    {
        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'widenDeliveryManIdentityImage');
        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'narrowDeliveryManIdentityImage');

        $this->assertSame('varchar', Schema::getColumnType('delivery_men', 'identity_image'));
    }

    public function test_down_refuses_while_a_stored_value_is_longer_than_the_old_column(): void
    {
        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'widenDeliveryManIdentityImage');
        $identityImages = $this->identityImagesJson();
        DB::table('delivery_men')->insert(['seller_id' => 0, 'identity_image' => $identityImages]);

        try {
            $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'narrowDeliveryManIdentityImage');
            $this->fail('down() shortened a column holding a longer value.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Cannot shorten delivery_men.identity_image to 191 characters', $exception->getMessage());
        }

        $this->assertSame('text', Schema::getColumnType('delivery_men', 'identity_image'));
        $this->assertSame($identityImages, DB::table('delivery_men')->value('identity_image'));
    }

    public function test_the_install_dump_carries_the_text_column(): void
    {
        $dump = file_get_contents(base_path('installation/backup/database.sql'));

        preg_match('/CREATE TABLE `delivery_men` \((.*?)\) ENGINE/s', $dump, $table);

        $this->assertStringContainsString('`identity_image` text', $table[1] ?? '');
        $this->assertStringContainsString("'2026_10_27_095000_upgrade_passport_and_harden_auth_tokens'", $dump);
    }

    private function identityImagesJson(): string
    {
        $images = [];

        for ($index = 0; $index < self::IMAGE_COUNT; $index++) {
            $images[] = ['image_name' => '2026-11-04-'.bin2hex(random_bytes(7)).'.webp', 'storage' => 'public'];
        }

        return json_encode($images);
    }
}
