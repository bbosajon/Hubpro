<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\VerifyCsrfToken;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

class SourceSecurityTest extends TestCase
{
    private const SOURCE_ROOTS = ['app', 'config', 'routes', 'Modules', 'resources/views', 'resources/themes'];

    private const MODEL_ROOTS = ['app/Models', 'Modules'];

    private const SKIPPED_PATHS = '#(^|/)(vendor|node_modules|tests|Tests)/|^Modules/Gateways/#';

    private const SECRET_PATTERNS = [
        'Stripe live key' => '/sk_live_[0-9a-zA-Z]{10,}/',
        'AWS access key' => '/AKIA[0-9A-Z]{16}/',
        'private key block' => '/-----BEGIN (RSA |EC |OPENSSH )?PRIVATE KEY-----/',
        'Google API key' => '/AIza[0-9A-Za-z_\-]{35}/',
        'Slack token' => '/xox[bp]-[0-9a-zA-Z\-]{10,}/',
    ];

    private const MAX_SCANNED_FILE_BYTES = 5000000;

    private const UNESCAPED_REQUEST_OUTPUT = '/\{!!\s*(request\(|\$request\b|old\(|\$_(GET|POST|REQUEST|COOKIE)\b)/';

    private const OPEN_GUARDED_MODEL = '/protected\s+\$guarded\s*=\s*\[\s*\]/';

    private const OPEN_GUARDED_MODEL_BASELINE = [];

    private const CSRF_EXEMPT_BASELINE = [
        '/success',
        '/cancel',
        '/fail',
        '/ipn',
        '/bkash/*',
        '/paytabs-response',
        '/paytm*',
        'payment/paytabs/callback*',
    ];

    public function test_no_credential_is_hardcoded_in_the_source(): void
    {
        $found = [];

        foreach ($this->sourceFiles(roots: self::SOURCE_ROOTS, suffix: '.php') as $path => $contents) {
            foreach (self::SECRET_PATTERNS as $label => $pattern) {
                if (preg_match($pattern, $contents) === 1) {
                    $found[] = $label.' in '.$path;
                }
            }
        }

        $this->assertSame([], $found, "Move these credentials into .env or the settings table:\n".implode("\n", $found));
    }

    public function test_no_tracked_file_holds_a_private_key(): void
    {
        $basePath = dirname(__DIR__, 3);
        $trackedFiles = array_filter(explode("\n", (string) shell_exec('git -C '.escapeshellarg($basePath).' ls-files')));
        $found = [];

        foreach ($trackedFiles as $relativePath) {
            $absolutePath = $basePath.'/'.$relativePath;

            if (preg_match(self::SKIPPED_PATHS, $relativePath) === 1 || ! is_file($absolutePath) || filesize($absolutePath) > self::MAX_SCANNED_FILE_BYTES) {
                continue;
            }

            if (preg_match(self::SECRET_PATTERNS['private key block'], (string) file_get_contents($absolutePath)) === 1) {
                $found[] = $relativePath;
            }
        }

        $this->assertSame([], $found, "These committed files contain a private key. Rotate the key, remove the file from git and keep it out of public/:\n".implode("\n", $found));
    }

    public function test_no_view_prints_request_input_unescaped(): void
    {
        $found = [];

        foreach ($this->sourceFiles(roots: ['resources', 'Modules'], suffix: '.blade.php') as $path => $contents) {
            if (preg_match(self::UNESCAPED_REQUEST_OUTPUT, $contents) === 1) {
                $found[] = $path;
            }
        }

        $this->assertSame([], $found, "These views print request input through {!! !!}, which allows XSS:\n".implode("\n", $found));
    }

    public function test_no_new_model_opens_every_column_to_mass_assignment(): void
    {
        $openModels = [];

        foreach ($this->sourceFiles(roots: self::MODEL_ROOTS, suffix: '.php') as $path => $contents) {
            if (str_contains($path, '/Models/') && preg_match(self::OPEN_GUARDED_MODEL, $contents) === 1) {
                $openModels[] = $path;
            }
        }

        sort($openModels);

        $this->assertSame(self::OPEN_GUARDED_MODEL_BASELINE, $openModels, 'A model declares $guarded = []. Declare $fillable instead; remove a fixed model from the baseline.');
    }

    public function test_csrf_exemptions_match_the_reviewed_list(): void
    {
        $except = (new ReflectionClass(VerifyCsrfToken::class))->getProperty('except')->getDefaultValue();

        $this->assertSame(self::CSRF_EXEMPT_BASELINE, $except, 'The CSRF exemption list changed. Review the new entry in docs/audits/SECURITY.md before updating this baseline.');
    }

    private function sourceFiles(array $roots, string $suffix): iterable
    {
        $basePath = dirname(__DIR__, 3);

        foreach ($roots as $root) {
            if (! is_dir($basePath.'/'.$root)) {
                continue;
            }

            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($basePath.'/'.$root, FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                $relativePath = substr($file->getPathname(), strlen($basePath) + 1);

                if (! str_ends_with($relativePath, $suffix) || preg_match(self::SKIPPED_PATHS, $relativePath) === 1) {
                    continue;
                }

                yield $relativePath => (string) file_get_contents($file->getPathname());
            }
        }
    }
}
