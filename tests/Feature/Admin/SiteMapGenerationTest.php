<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Settings\SiteMapController;
use App\Jobs\GenerateSiteMapJob;
use App\Services\New\SiteMapService;
use ErrorException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class SiteMapGenerationTest extends TestCase
{
    private string $directory;

    private array $filesBefore = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = storage_path('app/public/'.SiteMapService::STORAGE_DIRECTORY);
        File::ensureDirectoryExists($this->directory);
        $this->filesBefore = $this->directoryEntries();
    }

    protected function tearDown(): void
    {
        File::delete(array_diff($this->directoryEntries(), $this->filesBefore));

        parent::tearDown();
    }

    public function test_generation_request_pushes_the_job_on_the_exports_queue_without_running_it(): void
    {
        Queue::fake();

        app(SiteMapController::class)->getGenerate();

        Queue::assertPushed(GenerateSiteMapJob::class, function (GenerateSiteMapJob $job): bool {
            return $job->queue === 'exports' && $job->connection === 'database_exports';
        });
        Queue::assertPushedOn('exports', GenerateSiteMapJob::class);
    }

    public function test_second_request_while_one_is_pending_pushes_nothing(): void
    {
        Queue::fake();

        app(SiteMapController::class)->getGenerate();
        app(SiteMapController::class)->getGenerateAndUpload();

        Queue::assertPushed(GenerateSiteMapJob::class, 1);
    }

    public function test_job_is_unique_for_its_timeout(): void
    {
        $job = new GenerateSiteMapJob;

        $this->assertSame($job->timeout, $job->uniqueFor);
    }

    public function test_failed_build_leaves_no_partial_file(): void
    {
        $urls = (function () {
            yield ['loc' => 'https://example.test/one'];

            throw new RuntimeException('build failed');
        })();

        try {
            app(SiteMapService::class)->generate(urls: $urls);
            $this->fail('Expected the build to throw');
        } catch (RuntimeException) {
        }

        $this->assertSame([], array_values(array_diff($this->directoryEntries(), $this->filesBefore)));
    }

    public function test_successful_build_leaves_only_final_files(): void
    {
        $fileName = app(SiteMapService::class)->generate(urls: [['loc' => 'https://example.test/one']]);

        $created = array_map('basename', array_diff($this->directoryEntries(), $this->filesBefore));

        $this->assertSame([$fileName], array_values($created));
        $this->assertStringContainsString('https://example.test/one', File::get($this->directory.'/'.$fileName));
    }

    public function test_stale_temporary_files_are_swept_and_fresh_ones_are_kept(): void
    {
        $stalePath = $this->directory.'/.sitemap-killed-1.xml.tmp';
        $freshPath = $this->directory.'/.sitemap-running-1.xml.tmp';
        File::put($stalePath, 'partial');
        File::put($freshPath, 'partial');
        touch($stalePath, now()->subSeconds(SiteMapService::STALE_TEMPORARY_FILE_SECONDS + 60)->getTimestamp());

        app(SiteMapService::class)->generate(urls: [['loc' => 'https://example.test/one']]);

        $this->assertFileDoesNotExist($stalePath);
        $this->assertFileExists($freshPath);
    }

    public function test_stale_window_covers_the_job_timeout(): void
    {
        $this->assertGreaterThanOrEqual((new GenerateSiteMapJob)->timeout, SiteMapService::STALE_TEMPORARY_FILE_SECONDS);
    }

    public function test_failed_promotion_rolls_back_the_parts_already_moved(): void
    {
        Carbon::setTestNow(now()->addYears(5)->startOfSecond());
        $baseName = 'sitemap-'.Str::slug(Carbon::now());
        $blockingDirectory = $this->directory.'/'.$baseName.'.xml';
        File::ensureDirectoryExists($blockingDirectory);
        File::put($blockingDirectory.'/occupied', 'x');

        $urls = (function () {
            for ($index = 0; $index <= 25000; $index++) {
                yield ['loc' => 'https://example.test/page-'.$index];
            }
        })();

        try {
            app(SiteMapService::class)->generate(urls: $urls);
            $this->fail('Expected the promotion to fail');
        } catch (ErrorException|RuntimeException) {
        } finally {
            File::deleteDirectory($blockingDirectory);
            Carbon::setTestNow();
        }

        $this->assertSame([], array_values(array_diff($this->directoryEntries(), $this->filesBefore)));
    }

    public function test_last_generated_at_ignores_uploaded_files(): void
    {
        $generatedPath = $this->directory.'/sitemap-2099-01-01-000000.xml';
        $uploadedPath = $this->directory.'/sitemap-uploaded-2099-01-02-000000.xml';
        File::put($generatedPath, '<urlset/>');
        File::put($uploadedPath, '<urlset/>');
        touch($generatedPath, now()->addYears(70)->getTimestamp());
        touch($uploadedPath, now()->addYears(71)->getTimestamp());

        $lastGeneratedAt = app(SiteMapService::class)->getLastGeneratedAt();

        $this->assertSame(filemtime($generatedPath), $lastGeneratedAt?->getTimestamp());
    }

    private function directoryEntries(): array
    {
        return File::glob($this->directory.'/{,.}*.{xml,tmp}', GLOB_BRACE) ?: [];
    }
}
