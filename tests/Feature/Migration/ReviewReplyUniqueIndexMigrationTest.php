<?php

namespace Tests\Feature\Migration;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Concerns\RunsMigrationSteps;
use Tests\TestCase;

class ReviewReplyUniqueIndexMigrationTest extends TestCase
{
    use RunsMigrationSteps;

    private const THROWAWAY_PREFIX = 'regen_dump_reply_index_';

    private const CONNECTION = 'review_reply_unique_index';

    private const MIGRATION = 'database/migrations/2026_10_19_152510_add_product_read_models_and_report_indexes.php';

    private const INDEX_NAME = 'review_replies_review_replier_unique';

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

        DB::statement('CREATE TABLE `review_replies` (
            `id` bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `review_id` int NOT NULL,
            `added_by_id` int DEFAULT NULL,
            `added_by` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
            `reply_text` text COLLATE utf8mb4_unicode_ci,
            `created_at` timestamp NULL DEFAULT NULL,
            `updated_at` timestamp NULL DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    protected function tearDown(): void
    {
        DB::purge(self::CONNECTION);
        config(['database.default' => $this->originalConnection]);
        DB::statement("DROP DATABASE IF EXISTS `{$this->database}`");

        parent::tearDown();
    }

    public function test_up_keeps_the_newest_admin_reply_and_the_newest_reply_of_each_seller_then_adds_the_unique_key(): void
    {
        $this->insertReplies([
            [1, 'admin', 1, 'old admin'],
            [1, 'admin', 7, 'newest admin by another admin'],
            [1, 'seller', 3, 'old seller three'],
            [1, 'seller', 3, 'newest seller three'],
            [1, 'seller', 4, 'only seller four'],
            [2, 'admin', 1, 'other review admin'],
        ]);

        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'addUniqueReviewReplier');

        $this->assertSame(
            [
                [1, 'admin', 'newest admin by another admin'],
                [1, 'seller', 'newest seller three'],
                [1, 'seller', 'only seller four'],
                [2, 'admin', 'other review admin'],
            ],
            DB::table('review_replies')->orderBy('review_id')->orderBy('added_by')->orderBy('id')->get()
                ->map(fn ($reply): array => [(int) $reply->review_id, $reply->added_by, $reply->reply_text])->all(),
        );
        $this->assertTrue(Schema::hasIndex('review_replies', self::INDEX_NAME));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->insertReplies([[1, 'seller', 3, 'duplicate']]);
    }

    public function test_a_second_up_and_down_are_safe(): void
    {
        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'addUniqueReviewReplier');
        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'addUniqueReviewReplier');
        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'dropIndexNamed', arguments: ['table' => 'review_replies', 'name' => self::INDEX_NAME]);

        $this->assertFalse(Schema::hasIndex('review_replies', self::INDEX_NAME));

        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'dropIndexNamed', arguments: ['table' => 'review_replies', 'name' => self::INDEX_NAME]);
        $this->assertFalse(Schema::hasIndex('review_replies', self::INDEX_NAME));
    }

    private function insertReplies(array $rows): void
    {
        foreach ($rows as [$reviewId, $addedBy, $addedById, $text]) {
            DB::table('review_replies')->insert([
                'review_id' => $reviewId,
                'added_by' => $addedBy,
                'added_by_id' => $addedById,
                'reply_text' => $text,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
