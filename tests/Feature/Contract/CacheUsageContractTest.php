<?php

namespace Tests\Feature\Contract;

use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

class CacheUsageContractTest extends TestCase
{
    private const SCANNED_DIRECTORIES = ['app', 'Modules'];

    private const EXCLUDED_DIRECTORY_NAMES = ['vendor', 'tests', 'node_modules'];

    private const RAW_CACHE_PATTERN = '/(^|[^A-Za-z0-9_])Cache::|(^|[^A-Za-z0-9_>:$])cache\\(/';

    private const ALLOWED_FILES = [
        'app/Services/Cache/AppCache.php' => 'the cache API itself',
        'app/Console/Commands/AppCachePrune.php' => 'prunes expired entries from the file store',
        'app/Utils/settings.php' => 'installed flag read before the database is reachable',
        'app/Utils/language.php' => 'translation provider rate-limit flag',
        'app/Utils/FileExistenceCache.php' => 'positive-only remote storage existence probe, forgotten per path on delete',
        'app/Services/New/SocialProfileService.php' => 'Google sign-in public keys, remote fetch',
        'app/Traits/ActivationClass.php' => 'addon licence check',
        'app/Traits/PushNotificationTrait.php' => 'FCM OAuth access token',
        'app/Traits/QueuedNotificationListenerTrait.php' => 'per-recipient delivered flag that makes a retried job idempotent',
        'app/Http/Middleware/DatabaseRefreshMiddleware.php' => 'demo database refresh flag',
        'app/Http/Middleware/DetectMobile.php' => 'report-throttle flag so a failing deep-link lookup is reported once an hour, not per request',
        'app/Http/Middleware/IdempotencyKeyMiddleware.php' => 'idempotency key lock and the replayed response, kept 24 hours',
        'app/Utils/module-helper.php' => 'report-throttle flags so a broken addon info or route file is reported once an hour, not per request',
        'app/Console/Commands/DatabaseRefresh.php' => 'demo database refresh flag',
        'app/Console/Commands/BackfillProductAggregates.php' => 'resume cursor of an interruptible backfill',
        'app/Builder/CheckoutProvider.php' => 'order placement lock',
        'app/Listeners/CheckoutOrderPlacementListener.php' => 'order placement lock',
        'Modules/Wholesale/app/Listeners/CheckoutOrderPlacementListener.php' => 'order placement lock',
        'app/Services/New/FirebaseOtpService.php' => 'Firebase OTP session',
        'app/Services/New/Language/LanguageService.php' => 'bulk translation progress and start lock',
        'app/Services/New/MapApiService.php' => 'conditional store: only successful map provider responses are kept',
        'app/Services/ProductRecommendationService.php' => 'keyword to tag map that may call a paid AI provider, kept 30 days',
        'Modules/Courier/CourierProviders/CourierProvider.php' => 'isolated addon that may not depend on the host AppCache: carrier access token, skipped during a connection test',
        'Modules/Courier/CourierProviders/GarudaExpressProvider.php' => 'isolated addon that may not depend on the host AppCache: carrier district list',
        'Modules/Courier/CourierProviders/NepalCanMoveProvider.php' => 'isolated addon that may not depend on the host AppCache: carrier branch list',
        'Modules/Courier/CourierProviders/PathaoProvider.php' => 'isolated addon that may not depend on the host AppCache: carrier access token',
        'Modules/Courier/CourierProviders/ShiprocketProvider.php' => 'isolated addon that may not depend on the host AppCache: carrier access token',
        'Modules/Courier/CourierProviders/TcsProvider.php' => 'isolated addon that may not depend on the host AppCache: carrier access token and setup lists',
        'Modules/Courier/app/Services/New/CourierService.php' => 'isolated addon that may not depend on the host AppCache: one carrier booking per order lock',
        'Modules/Auction/app/Console/Commands/ProcessExpiredAuctionClaimsCommand.php' => 'the scheduler interrupt flag Laravel keeps in the raw cache, so a long claim sweep stops on schedule:interrupt',
    ];

    #[Test]
    public function raw_cache_facade_calls_stay_inside_the_allowed_files(): void
    {
        $offenders = array_values(array_diff($this->filesUsingRawCache(), array_keys(self::ALLOWED_FILES)));

        $this->assertSame([], $offenders, 'Copy database data through AppCache::remember(); raw Cache:: is for coordination state only.');
    }

    private function filesUsingRawCache(): array
    {
        $files = [];
        $ignoredFiles = $this->gitIgnoredFiles();

        foreach (self::SCANNED_DIRECTORIES as $directory) {
            foreach ($this->phpFilesIn(directory: base_path($directory)) as $file) {
                $relativePath = ltrim(str_replace(base_path(), '', $file->getPathname()), DIRECTORY_SEPARATOR);

                if (isset($ignoredFiles[$relativePath])) {
                    continue;
                }

                if (preg_match(self::RAW_CACHE_PATTERN, $this->codeWithoutStringsAndComments(path: $file->getPathname())) === 1) {
                    $files[] = $relativePath;
                }
            }
        }

        sort($files);

        return $files;
    }

    private function gitIgnoredFiles(): array
    {
        $output = (string) shell_exec('git -C '.escapeshellarg(base_path()).' ls-files --others --ignored --exclude-standard -- '.implode(' ', self::SCANNED_DIRECTORIES).' 2>/dev/null');

        return array_flip(array_filter(explode("\n", $output)));
    }

    private function codeWithoutStringsAndComments(string $path): string
    {
        $code = '';

        foreach (token_get_all((string) file_get_contents($path)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }

    private function phpFilesIn(string $directory): iterable
    {
        if (! is_dir($directory)) {
            return [];
        }

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS));

        return array_filter(
            iterator_to_array($iterator, false),
            fn (SplFileInfo $file): bool => $file->isFile()
                && str_ends_with($file->getFilename(), '.php')
                && array_intersect(explode(DIRECTORY_SEPARATOR, $file->getPath()), self::EXCLUDED_DIRECTORY_NAMES) === [],
        );
    }
}
