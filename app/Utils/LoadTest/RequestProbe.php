<?php

namespace App\Utils\LoadTest;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RequestProbe
{
    private const BYTES_PER_MEGABYTE = 1048576;

    private const APP_FRAME_DIRECTORIES = ['/app/', '/Modules/'];

    private const DEPENDENCY_DIRECTORY = '/vendor/';

    private const FRAMES_SHOWN = 4;

    private const SQL_LENGTH = 170;

    private const BODY_PREVIEW_LENGTH = 300;

    private array $queries = [];

    private float $minimumQueryMs = 0.0;

    public function __construct(private readonly Kernel $kernel)
    {
        DB::listen(function (QueryExecuted $query): void {
            if ($query->time < $this->minimumQueryMs) {
                return;
            }

            $this->queries[] = [
                'ms' => round((float) $query->time, 1),
                'memory_mb' => round(memory_get_usage() / self::BYTES_PER_MEGABYTE),
                'sql' => substr($query->sql, 0, self::SQL_LENGTH),
                'frames' => $this->getAppFrames(),
            ];
        });
    }

    public function probe(string $url, bool $acceptsHtml, float $minimumQueryMs): array
    {
        $this->queries = [];
        $this->minimumQueryMs = $minimumQueryMs;
        $request = Request::create(uri: $url, server: ['HTTP_ACCEPT' => $acceptsHtml ? 'text/html' : 'application/json']);
        $startedAt = hrtime(true);
        $response = $this->kernel->handle($request);
        $elapsedMs = (hrtime(true) - $startedAt) / 1e6;
        $body = (string) $response->getContent();
        $this->kernel->terminate($request, $response);

        return [
            'status' => $response->getStatusCode(),
            'ms' => round($elapsedMs),
            'peak_mb' => round(memory_get_peak_usage() / self::BYTES_PER_MEGABYTE),
            'body_bytes' => strlen($body),
            'body_preview' => substr($body, 0, self::BODY_PREVIEW_LENGTH),
            'queries' => $this->queries,
        ];
    }

    private function getAppFrames(): array
    {
        $frames = [];

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $file = $frame['file'] ?? '';

            if ($file === '' || str_contains($file, self::DEPENDENCY_DIRECTORY) || $file === __FILE__ || ! $this->isAppFile(file: $file)) {
                continue;
            }

            $frames[] = basename($file).':'.($frame['line'] ?? 0);

            if (count($frames) === self::FRAMES_SHOWN) {
                break;
            }
        }

        return $frames;
    }

    private function isAppFile(string $file): bool
    {
        foreach (self::APP_FRAME_DIRECTORIES as $directory) {
            if (str_contains($file, $directory)) {
                return true;
            }
        }

        return false;
    }
}
