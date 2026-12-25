<?php

namespace App\Services\New;

use App\Utils\FileManagerLogic;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use XMLWriter;

class SiteMapService
{
    public const STORAGE_DIRECTORY = 'sitemap';

    private const PUBLISHED_FILE_NAME = 'sitemap.xml';

    private const FILE_EXTENSION = '.xml';

    private const URL_PRIORITY = '0.8';

    private const URL_CHANGE_FREQUENCY = 'weekly';

    private const SITEMAP_NAMESPACE = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    private const MAX_URLS_PER_FILE = 25000;

    private const FLUSH_EVERY_URLS = 1000;

    private const PUBLISHED_FILE_PERMISSION = 0777;

    private const TEMPORARY_SUFFIX = '.tmp';

    public const STALE_TEMPORARY_FILE_SECONDS = 1800;

    private const GENERATED_PREFIX = 'sitemap-';

    private const UPLOADED_PREFIX = 'sitemap-uploaded-';

    private const GENERATED_INDEX_PATTERN = '/^sitemap-\d{4}-\d{2}-\d{2}-\d{6}\.xml$/';

    /** @return array<int, array{name: string, size: string, created_at: Carbon, modified_at: Carbon}> */
    public function getSitemapFiles(): array
    {
        $directory = $this->directory();
        File::ensureDirectoryExists($directory);

        $files = [];
        foreach (File::files($directory) as $file) {
            $files[] = [
                'name' => $file->getFilename(),
                'size' => FileManagerLogic::formatBytes($file->getSize()),
                'created_at' => Carbon::createFromTimestamp($file->getCTime()),
                'modified_at' => Carbon::createFromTimestamp($file->getMTime()),
            ];
        }

        usort($files, fn (array $first, array $second) => $second['modified_at'] <=> $first['modified_at']);

        return $files;
    }

    public function getLastGeneratedAt(): ?Carbon
    {
        foreach ($this->getSitemapFiles() as $file) {
            if (preg_match(self::GENERATED_INDEX_PATTERN, $file['name']) === 1) {
                return $file['modified_at'];
            }
        }

        return null;
    }

    /** @param  iterable<int, array{loc: string, lastmod?: ?CarbonInterface}>  $urls */
    public function generate(iterable $urls, bool $publish = false): string
    {
        $generatedAt = Carbon::now();
        $directory = $this->directory();
        File::ensureDirectoryExists($directory);
        $this->deleteStaleTemporaryFiles(directory: $directory);

        $baseName = self::GENERATED_PREFIX.Str::slug($generatedAt);
        $primaryFileName = $baseName.self::FILE_EXTENSION;

        try {
            $urlSetFiles = $this->writeUrlSets(urls: $urls, directory: $directory, baseName: $baseName, generatedAt: $generatedAt);

            if (count($urlSetFiles) > 1) {
                $this->writeIndex(path: $this->temporaryPath(path: $directory.'/'.$primaryFileName), urlSetFiles: $urlSetFiles, generatedAt: $generatedAt);
            }

            $this->promoteTemporaryFiles(directory: $directory, urlSetFiles: $urlSetFiles, primaryFileName: $primaryFileName);
        } catch (Throwable $exception) {
            File::delete(File::glob($directory.'/.'.$baseName.'*'.self::TEMPORARY_SUFFIX) ?: []);

            throw $exception;
        }

        if ($publish) {
            $this->publish(path: $directory.'/'.$primaryFileName);
        }

        return $primaryFileName;
    }

    public function findSitemapPath(string $fileName): ?string
    {
        $fileName = basename($fileName);
        $path = $this->directory().'/'.$fileName;

        return Str::endsWith($fileName, self::FILE_EXTENSION) && File::exists($path) ? $path : null;
    }

    public function storeUploadedFile(UploadedFile $file): void
    {
        $directory = $this->directory();
        File::ensureDirectoryExists($directory);

        $contents = File::get($file->getRealPath());

        $this->writeAtomically(path: $directory.'/'.self::UPLOADED_PREFIX.Str::slug(Carbon::now()).self::FILE_EXTENSION, contents: $contents);
        $this->writeAtomically(path: public_path(self::PUBLISHED_FILE_NAME), contents: $contents);
        $this->writeAtomically(path: base_path(self::PUBLISHED_FILE_NAME), contents: $contents);
    }

    public function delete(string $fileName): bool
    {
        $path = $this->findSitemapPath(fileName: $fileName);

        if ($path === null) {
            return false;
        }

        File::delete($this->urlSetPathsOf(path: $path));

        return File::delete($path);
    }

    /**
     * @param  iterable<int, array{loc: string, lastmod?: ?CarbonInterface}>  $urls
     * @return array<int, string>
     */
    private function writeUrlSets(iterable $urls, string $directory, string $baseName, Carbon $generatedAt): array
    {
        $fileNames = [];
        $writer = null;
        $writtenToFile = 0;
        $seen = [];

        foreach ($urls as $url) {
            $location = $url['loc'] ?? null;

            if (! is_string($location) || $location === '' || isset($seen[$location])) {
                continue;
            }

            $seen[$location] = true;

            if ($writer === null) {
                $fileNames[] = $baseName.'-'.(count($fileNames) + 1).self::FILE_EXTENSION;
                $writer = $this->openUrlSet(path: $this->temporaryPath(path: $directory.'/'.end($fileNames)));
            }

            $this->writeUrl(writer: $writer, location: $location, lastModifiedAt: $url['lastmod'] ?? $generatedAt);
            $writtenToFile++;

            if ($writtenToFile % self::FLUSH_EVERY_URLS === 0) {
                $writer->flush();
            }

            if ($writtenToFile === self::MAX_URLS_PER_FILE) {
                $this->closeDocument(writer: $writer);
                $writer = null;
                $writtenToFile = 0;
            }
        }

        if ($writer === null && $fileNames === []) {
            $fileNames[] = $baseName.'-1'.self::FILE_EXTENSION;
            $writer = $this->openUrlSet(path: $this->temporaryPath(path: $directory.'/'.end($fileNames)));
        }

        if ($writer !== null) {
            $this->closeDocument(writer: $writer);
        }

        return $fileNames;
    }

    private function openUrlSet(string $path): XMLWriter
    {
        $writer = new XMLWriter;
        $writer->openUri($path);
        $writer->setIndent(true);
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElement('urlset');
        $writer->writeAttribute('xmlns', self::SITEMAP_NAMESPACE);

        return $writer;
    }

    private function writeUrl(XMLWriter $writer, string $location, ?CarbonInterface $lastModifiedAt): void
    {
        $writer->startElement('url');
        $writer->writeElement('loc', $location);

        if ($lastModifiedAt !== null) {
            $writer->writeElement('lastmod', $lastModifiedAt->toAtomString());
        }

        $writer->writeElement('changefreq', self::URL_CHANGE_FREQUENCY);
        $writer->writeElement('priority', self::URL_PRIORITY);
        $writer->endElement();
    }

    /** @param  array<int, string>  $urlSetFiles */
    private function writeIndex(string $path, array $urlSetFiles, Carbon $generatedAt): void
    {
        $writer = new XMLWriter;
        $writer->openUri($path);
        $writer->setIndent(true);
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElement('sitemapindex');
        $writer->writeAttribute('xmlns', self::SITEMAP_NAMESPACE);

        foreach ($urlSetFiles as $fileName) {
            $writer->startElement('sitemap');
            $writer->writeElement('loc', $this->publicUrl(fileName: $fileName));
            $writer->writeElement('lastmod', $generatedAt->toAtomString());
            $writer->endElement();
        }

        $this->closeDocument(writer: $writer);
    }

    private function closeDocument(XMLWriter $writer): void
    {
        $writer->endElement();
        $writer->endDocument();
        $writer->flush();
    }

    private function publish(string $path): void
    {
        foreach ([public_path(self::PUBLISHED_FILE_NAME), base_path(self::PUBLISHED_FILE_NAME)] as $publishedPath) {
            $this->allowWriting(path: $publishedPath);
            $temporaryPath = $this->temporaryPath(path: $publishedPath);
            File::copy($path, $temporaryPath);
            File::move($temporaryPath, $publishedPath);
            $this->allowWriting(path: $publishedPath);
        }
    }

    private function writeAtomically(string $path, string $contents): void
    {
        $temporaryPath = $this->temporaryPath(path: $path);
        File::put($temporaryPath, $contents);
        File::move($temporaryPath, $path);
    }

    /** @param  array<int, string>  $urlSetFiles */
    private function promoteTemporaryFiles(string $directory, array $urlSetFiles, string $primaryFileName): void
    {
        $promotions = count($urlSetFiles) === 1
            ? [$urlSetFiles[0] => $primaryFileName]
            : array_combine($urlSetFiles, $urlSetFiles) + [$primaryFileName => $primaryFileName];

        $promotedPaths = [];

        try {
            foreach ($promotions as $temporaryFileName => $finalFileName) {
                $finalPath = $directory.'/'.$finalFileName;

                if (! File::move($this->temporaryPath(path: $directory.'/'.$temporaryFileName), $finalPath)) {
                    throw new RuntimeException('Sitemap file '.$finalFileName.' could not be promoted');
                }

                $promotedPaths[] = $finalPath;
            }
        } catch (Throwable $exception) {
            File::delete($promotedPaths);

            throw $exception;
        }
    }

    private function deleteStaleTemporaryFiles(string $directory): void
    {
        $staleBefore = Carbon::now()->subSeconds(self::STALE_TEMPORARY_FILE_SECONDS)->getTimestamp();
        $temporaryPaths = array_merge(
            File::glob($directory.'/.'.self::GENERATED_PREFIX.'*'.self::TEMPORARY_SUFFIX) ?: [],
            [$this->temporaryPath(path: public_path(self::PUBLISHED_FILE_NAME)), $this->temporaryPath(path: base_path(self::PUBLISHED_FILE_NAME))],
        );

        foreach ($temporaryPaths as $temporaryPath) {
            if (File::exists($temporaryPath) && File::lastModified($temporaryPath) < $staleBefore) {
                File::delete($temporaryPath);
            }
        }
    }

    private function temporaryPath(string $path): string
    {
        return dirname($path).'/.'.basename($path).self::TEMPORARY_SUFFIX;
    }

    private function allowWriting(string $path): void
    {
        if (File::exists($path)) {
            @chmod($path, self::PUBLISHED_FILE_PERMISSION);
        }
    }

    /** @return array<int, string> */
    private function urlSetPathsOf(string $path): array
    {
        return File::glob(Str::beforeLast($path, self::FILE_EXTENSION).'-*'.self::FILE_EXTENSION) ?: [];
    }

    private function publicUrl(string $fileName): string
    {
        return dynamicStorage('storage/app/public/'.self::STORAGE_DIRECTORY.'/'.$fileName);
    }

    private function directory(): string
    {
        return storage_path('app/public/'.self::STORAGE_DIRECTORY);
    }
}
