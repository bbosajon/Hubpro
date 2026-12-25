<?php

namespace Tests\Feature\LoadTest;

use Database\Seeders\LoadTest\LoadTestManifest;
use Database\Seeders\LoadTest\Scenario\ImagePool;
use Database\Seeders\LoadTest\Scenario\RandomSource;
use Database\Seeders\LoadTest\Scenario\Registry;
use Database\Seeders\LoadTest\SchemaInspector;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ScenarioImagePoolTest extends TestCase
{
    use DatabaseTransactions;

    private const SAVED_IMAGE = 'loadtest-pool-saved.png';

    private const MISSING_IMAGE = 'loadtest-pool-missing.png';

    private const DISK_ONLY_IMAGE = 'loadtest-pool-disk-only.png';

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = storage_path('app/public/'.ImagePool::NOTIFICATION);
        File::ensureDirectoryExists($this->directory);
        File::put($this->directory.'/'.self::SAVED_IMAGE, 'image');
        File::put($this->directory.'/'.self::DISK_ONLY_IMAGE, 'image');
    }

    protected function tearDown(): void
    {
        File::delete([$this->directory.'/'.self::SAVED_IMAGE, $this->directory.'/'.self::DISK_ONLY_IMAGE]);

        parent::tearDown();
    }

    public function test_images_saved_in_existing_rows_win_over_the_folder_scan(): void
    {
        DB::table('notifications')->update(['image' => self::SAVED_IMAGE]);
        DB::table('notifications')->insert([
            ['title' => 'Saved image', 'description' => 'Saved image', 'image' => self::SAVED_IMAGE, 'created_at' => now(), 'updated_at' => now()],
            ['title' => 'Missing image', 'description' => 'Missing image', 'image' => self::MISSING_IMAGE, 'created_at' => now(), 'updated_at' => now()],
            ['title' => 'Placeholder', 'description' => 'Placeholder', 'image' => 'def.png', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $pool = new ImagePool(random: new RandomSource(seed: 6), registry: $this->registry());

        $picks = array_unique(array_map(static fn (): string => $pool->pick(ImagePool::NOTIFICATION), range(1, 50)));

        $this->assertSame([self::SAVED_IMAGE], array_values($picks));
    }

    public function test_the_folder_scan_is_used_when_no_saved_image_exists_on_disk(): void
    {
        DB::table('notifications')->update(['image' => self::MISSING_IMAGE]);
        $pool = new ImagePool(random: new RandomSource(seed: 6), registry: $this->registry());

        $picks = array_map(static fn (): string => $pool->pick(ImagePool::NOTIFICATION), range(1, 50));

        $this->assertNotContains(self::MISSING_IMAGE, $picks);
        $this->assertNotContains('def.png', $picks);
        $this->assertContains(self::DISK_ONLY_IMAGE, array_map('basename', File::files($this->directory)));
    }

    public function test_an_empty_folder_falls_back_to_the_placeholder(): void
    {
        $pool = new ImagePool(random: new RandomSource(seed: 6), registry: $this->registry());

        $this->assertSame('def.png', $pool->pick('loadtest-folder-that-does-not-exist'));
        $this->assertFalse($pool->hasImages('loadtest-folder-that-does-not-exist'));
    }

    private function registry(): Registry
    {
        $schema = new SchemaInspector(connectionName: config('database.default'));

        return new Registry(schema: $schema, manifest: new LoadTestManifest(connectionName: config('database.default'), databaseName: $schema->databaseName()));
    }
}
