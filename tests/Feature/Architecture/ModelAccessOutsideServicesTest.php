<?php

namespace Tests\Feature\Architecture;

use FilesystemIterator;
use Generator;
use PhpToken;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class ModelAccessOutsideServicesTest extends TestCase
{
    private const PHP_ROOTS = ['app', 'routes'];

    private const BLADE_ROOTS = ['resources'];

    private const MODULE_DIRECTORIES_NOT_SCANNED_FOR_PHP = ['config', 'database', 'docs', 'Documentation', 'lang', 'module-assets', 'node_modules', 'payload', 'postman', 'public', 'resources', 'tests', 'Tests', 'vendor'];

    private const DEPENDENCY_DIRECTORY_PATTERN = '#^vendor/|^Modules/[^/]+/vendor/|(^|/)node_modules/#';

    private const SERVICE_LAYER_PATTERN = '#^(app|Modules/[^/]+/app)/(Services|Models)/#';

    private const MODEL_NAMESPACE_PATTERN = '/^(App\\\\Models|Modules\\\\[A-Za-z0-9_]+\\\\(app\\\\)?Models)\\\\/';

    private const MODEL_WIRING_METHODS = ['observe', 'resolveRelationUsing'];

    private const QUERY_BUILDER_FACADES = ['DB', 'Illuminate\\Support\\Facades\\DB'];

    private const QUERY_BUILDER_METHODS = ['table', 'select', 'selectOne', 'scalar', 'raw', 'statement', 'insert', 'update', 'delete', 'unprepared'];

    private const CONNECTION_METHOD = 'connection';

    private const CONTAINER_RESOLVER_FUNCTIONS = ['app', 'resolve'];

    private const CLASS_REFERENCE_KEYWORDS = ['self', 'parent', 'static'];

    private const BLADE_PHP_OPENING_PATTERN = '/(?<!@)\{\{|(?<!@)\{!!|<\?php\b|<\?=|(?<![\w@])@php\b(?![ \t]*\()|(?<![\w@])@(\w+)[ \t]*\(/';

    private const BLADE_USE_DIRECTIVE = 'use';

    private const CSS_AT_RULES = ['charset', 'container', 'document', 'import', 'keyframes', 'layer', 'media', 'namespace', 'page', 'supports'];

    private const BASELINE_FILE = 'tests/Feature/Architecture/model-access-baseline.php';

    private ?array $gitIgnoredFiles = null;

    public function test_model_access_calls_outside_services_match_the_baseline(): void
    {
        $baseline = $this->baseline();
        $counts = $this->scannedCounts();
        $violations = [];

        foreach ($counts as $relativePath => $count) {
            $violation = $this->describeBaselineViolation(relativePath: $relativePath, count: $count, baseline: $baseline);

            if ($violation !== null) {
                $violations[] = $violation;
            }
        }

        $violations = array_merge($violations, $this->describeStaleBaselineRows(scannedPaths: array_keys($counts), baseline: $baseline));

        $this->assertSame(
            [],
            $violations,
            'Model access outside services does not match '.self::BASELINE_FILE.". Move new calls into the owning service, and lower a row as soon as its file drops below it:\n".implode("\n", $violations)
        );
    }

    public function test_a_new_static_model_call_in_a_controller_is_reported(): void
    {
        $relativePath = 'app/Http/Controllers/Admin/ArchitectureGuardProbeController.php';
        $code = <<<'PHP'
            <?php

            namespace App\Http\Controllers\Admin;

            use App\Models\Product;
            use App\Models\Order as OrderModel;
            use Illuminate\Support\Facades\DB;

            class ArchitectureGuardProbeController
            {
                public function show(): void
                {
                    Product::find(1);
                    OrderModel::query()->where('id', 1)->first();
                    \App\Models\Shop::where('id', 1)->exists();
                    \Modules\Auction\app\Models\AuctionProduct::count();
                    DB::table('orders')->count();
                    DB::transaction(fn () => null);
                    Product::observe(ProductObserver::class);
                    Product::resolveRelationUsing('shop', fn () => null);
                    $class = Product::class;
                    $label = 'Product::find(2)';
                    self::helper();
                }
            }
            PHP;

        $count = $this->countModelAccessCalls(relativePath: $relativePath, code: $code);

        $this->assertSame(5, $count);
        $this->assertSame(
            "{$relativePath}: 5 calls, baseline 0",
            $this->describeBaselineViolation(relativePath: $relativePath, count: $count, baseline: $this->baseline())
        );
        $this->assertNull($this->describeBaselineViolation(relativePath: $relativePath, count: 5, baseline: [$relativePath => 5]));
    }

    public function test_a_file_below_its_baseline_row_is_reported(): void
    {
        $relativePath = 'app/Http/Controllers/Admin/ArchitectureGuardProbeController.php';

        $this->assertSame(
            "{$relativePath}: 4 calls, baseline 5. Lower the row in model-access-baseline.php to 4, or delete it",
            $this->describeBaselineViolation(relativePath: $relativePath, count: 4, baseline: [$relativePath => 5])
        );
        $this->assertSame(
            "{$relativePath}: 0 calls, baseline 3. Delete the row from model-access-baseline.php",
            $this->describeBaselineViolation(relativePath: $relativePath, count: 0, baseline: [$relativePath => 3])
        );
    }

    public function test_a_baseline_row_for_a_missing_file_is_reported(): void
    {
        $this->assertSame(
            [
                'app/Http/Controllers/RemovedController.php: baseline 2, but the file no longer exists or is no longer scanned. Delete the row from model-access-baseline.php',
                'app/Http/Controllers/EmptyRowController.php: baseline 0. Delete the row from model-access-baseline.php',
            ],
            $this->describeStaleBaselineRows(
                scannedPaths: ['app/Http/Controllers/KeptController.php', 'app/Http/Controllers/EmptyRowController.php'],
                baseline: [
                    'app/Http/Controllers/KeptController.php' => 1,
                    'app/Http/Controllers/RemovedController.php' => 2,
                    'app/Http/Controllers/EmptyRowController.php' => 0,
                ]
            )
        );
    }

    public function test_container_resolved_and_instantiated_models_are_counted(): void
    {
        $code = <<<'PHP'
            <?php

            namespace App\Http\Controllers\Admin;

            use App\Models\Product;
            use App\Services\New\ProductRetailService;

            class ArchitectureGuardProbeController
            {
                public function show(): void
                {
                    app(Product::class)->where('id', 1)->first();
                    resolve(Product::class);
                    \app(\App\Models\Order::class, ['attributes' => []]);
                    (new Product)->newQuery()->count();
                    (new \App\Models\Shop())->where('id', 1)->exists();
                    app(ProductRetailService::class)->find(id: 1);
                    $this->app(Product::class);
                    $product = new Product();
                    $service = new ProductRetailService(new \App\Models\Brand);
                    $class = Product::class;
                    $label = 'app(Product::class)';
                }
            }
            PHP;

        $this->assertSame(7, $this->countModelAccessCalls(relativePath: 'app/Http/Controllers/Admin/Probe.php', code: $code));
    }

    public function test_raw_and_connection_query_builder_calls_are_counted(): void
    {
        $code = <<<'PHP'
            <?php

            use Illuminate\Support\Facades\DB;

            DB::connection('mysql')->table('orders')->count();
            DB::connection()->select('select 1');
            DB::connection()->getPdo();
            DB::connection()->getDatabaseName();
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            DB::insert('insert into logs (id) values (1)');
            DB::update('update logs set id = 2');
            DB::delete('delete from logs');
            DB::unprepared('DROP TABLE logs');
            \DB::selectOne('select 1');
            DB::transaction(fn () => null);
            DB::beginTransaction();
            PHP;

        $this->assertSame(8, $this->countModelAccessCalls(relativePath: 'app/Console/Commands/Probe.php', code: $code));
    }

    public function test_a_static_model_call_in_blade_is_counted(): void
    {
        $code = <<<'BLADE'
            @use('App\Models\Category')
            @php
                use App\Models\Brand as BrandModel;
            @endphp
            {{ \App\Models\Product::where('status', 1)->count() }}
            {{ Category::find(1)?->name }}
            {{ BrandModel::query()->count() }}
            {{ \Modules\Auction\app\Models\AuctionEditHistory::TYPE_CREATE }}
            {{ \App\Utils\Helpers::currency_converter(1) }}
            {{-- \App\Models\Order::find(1) --}}
            BLADE;

        $this->assertSame(3, $this->countModelAccessCalls(relativePath: 'resources/views/probe.blade.php', code: $code));
    }

    public function test_blade_imports_in_every_form_are_resolved(): void
    {
        $code = <<<'BLADE'
            @use(App\Models\Category)
            @use(App\Models\Order, OrderModel)
            @use("App\Models\{Shop, Seller}")
            @php use App\Models\Brand; @endphp
            {{ Category::find(1)?->name }}
            {{ OrderModel::count() }}
            {{ Shop::query()->count() }}
            {{ Seller::where('status', 'approved')->count() }}
            @if(Brand::where('status', 1)->exists())
                <span>{{ translate('Brands') }}</span>
            @endif
            BLADE;

        $this->assertSame(5, $this->countModelAccessCalls(relativePath: 'resources/views/probe.blade.php', code: $code));
    }

    public function test_blade_container_and_raw_query_forms_are_counted(): void
    {
        $code = <<<'BLADE'
            @php($shopCount = app(\App\Models\Shop::class)->count())
            {{ (new \App\Models\Product)->newQuery()->count() }}
            {!! \Illuminate\Support\Facades\DB::connection()->table('orders')->count() !!}
            <?php \DB::statement('select 1'); ?>
            @include('partials.list', ['brands' => \App\Models\Brand::all()])
            BLADE;

        $this->assertSame(5, $this->countModelAccessCalls(relativePath: 'resources/views/probe.blade.php', code: $code));
    }

    public function test_model_looking_text_in_blade_strings_and_markup_is_not_counted(): void
    {
        $code = <<<'BLADE'
            @use('App\Models\Product')
            <script>
                let hint = "Product::find(1)";
                let other = 'Product::where(1)';
                Product::all();
            </script>
            <style>
                @media (max-width: 600px) { .item { width: 100%; } }
            </style>
            <p>Call Product::count() from the service instead.</p>
            {{ 'Product::find(2)' }}
            {{ translate('Use Product::query() carefully') }}
            @{{ Product::all() }}
            @verbatim
                {{ Product::all() }}
            @endverbatim
            BLADE;

        $this->assertSame(0, $this->countModelAccessCalls(relativePath: 'resources/views/probe.blade.php', code: $code));
    }

    public function test_only_dependency_directories_are_skipped(): void
    {
        $this->assertTrue($this->isScannable(relativePath: 'routes/vendor/routes.php', bladeOnly: false));
        $this->assertTrue($this->isScannable(relativePath: 'resources/views/admin-views/vendor/index.blade.php', bladeOnly: true));
        $this->assertTrue($this->isScannable(relativePath: 'resources/views/layouts/vendor/app.blade.php', bladeOnly: true));
        $this->assertTrue($this->isScannable(relativePath: 'Modules/Courier/resources/views/vendor/index.blade.php', bladeOnly: true));
        $this->assertTrue($this->isScannable(relativePath: 'Modules/Wholesale/resources/views/admin-views/vendor/list.blade.php', bladeOnly: true));
        $this->assertTrue($this->isScannable(relativePath: 'app/Http/Controllers/Vendor/ProductController.php', bladeOnly: false));
        $this->assertFalse($this->isScannable(relativePath: 'vendor/laravel/framework/src/Foo.php', bladeOnly: false));
        $this->assertFalse($this->isScannable(relativePath: 'Modules/Builder/vendor/autoload.php', bladeOnly: false));
        $this->assertFalse($this->isScannable(relativePath: 'resources/js/node_modules/pkg/index.blade.php', bladeOnly: true));
        $this->assertFalse($this->isScannable(relativePath: 'app/Services/New/ProductService.php', bladeOnly: false));
        $this->assertFalse($this->isScannable(relativePath: 'resources/views/admin-views/vendor/index.php', bladeOnly: true));
    }

    private function describeBaselineViolation(string $relativePath, int $count, array $baseline): ?string
    {
        $allowedCount = $baseline[$relativePath] ?? 0;

        if ($count > $allowedCount) {
            return "{$relativePath}: {$count} calls, baseline {$allowedCount}";
        }

        if ($count < $allowedCount) {
            return $count === 0
                ? "{$relativePath}: 0 calls, baseline {$allowedCount}. Delete the row from model-access-baseline.php"
                : "{$relativePath}: {$count} calls, baseline {$allowedCount}. Lower the row in model-access-baseline.php to {$count}, or delete it";
        }

        return null;
    }

    private function describeStaleBaselineRows(array $scannedPaths, array $baseline): array
    {
        $scanned = array_flip($scannedPaths);
        $staleRows = [];

        foreach ($baseline as $relativePath => $allowedCount) {
            if (! isset($scanned[$relativePath])) {
                $staleRows[] = "{$relativePath}: baseline {$allowedCount}, but the file no longer exists or is no longer scanned. Delete the row from model-access-baseline.php";
            } elseif ($allowedCount <= 0) {
                $staleRows[] = "{$relativePath}: baseline {$allowedCount}. Delete the row from model-access-baseline.php";
            }
        }

        return $staleRows;
    }

    private function baseline(): array
    {
        return require __DIR__.'/model-access-baseline.php';
    }

    private function scannedCounts(): array
    {
        $counts = [];

        foreach ($this->scannedFiles() as $relativePath => $absolutePath) {
            $counts[$relativePath] = $this->countModelAccessCalls(relativePath: $relativePath, code: (string) file_get_contents($absolutePath));
        }

        return $counts;
    }

    private function countModelAccessCalls(string $relativePath, string $code): int
    {
        return str_ends_with($relativePath, '.blade.php')
            ? $this->countBladeCalls(code: $code)
            : $this->countPhpCalls(code: $code);
    }

    private function countPhpCalls(string $code): int
    {
        $codeTokens = $this->tokensWithoutComments(code: $code);
        $codeWithoutComments = $this->tokensText(tokens: $codeTokens);
        $namespace = preg_match('/^\s*namespace\s+([^;{\s]+)/m', $codeWithoutComments, $match) === 1 ? $match[1] : '';

        return $this->countCallsInTokens(
            tokens: $this->tokensWithoutWhitespace(tokens: $codeTokens),
            imports: $this->importsFromUseStatements(code: $codeWithoutComments),
            namespace: $namespace
        );
    }

    private function countBladeCalls(string $code): int
    {
        $imports = [];
        $segmentTokens = [];

        foreach ($this->bladePhpSegments(code: $code) as $segment) {
            if ($segment['directive'] === self::BLADE_USE_DIRECTIVE) {
                $imports = array_merge($imports, $this->importsFromUseDirective(expression: $segment['code']));

                continue;
            }

            $tokens = $this->tokensWithoutComments(code: "<?php\n".$segment['code']."\n;");
            $imports = array_merge($imports, $this->importsFromUseStatements(code: $this->tokensText(tokens: $tokens)));
            $segmentTokens[] = $this->tokensWithoutWhitespace(tokens: $tokens);
        }

        $count = 0;

        foreach ($segmentTokens as $tokens) {
            $count += $this->countCallsInTokens(tokens: $tokens, imports: $imports, namespace: '');
        }

        return $count;
    }

    private function bladePhpSegments(string $code): array
    {
        $code = (string) preg_replace(['/\{\{--.*?--\}\}/s', '/(?<!@)@verbatim\b.*?@endverbatim/s'], '', $code);
        $segments = [];
        $offset = 0;

        while (preg_match(self::BLADE_PHP_OPENING_PATTERN, $code, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $opening = $match[0][0];
            $start = $match[0][1] + strlen($opening);
            $directive = $match[1][0] ?? '';
            $end = $this->bladeSegmentEnd(code: $code, opening: $opening, directive: $directive, start: $start);

            if ($end === null) {
                $offset = $start;

                continue;
            }

            $segments[] = ['directive' => $directive, 'code' => substr($code, $start, $end['length'])];
            $offset = $start + $end['length'] + $end['closingLength'];
        }

        return $segments;
    }

    private function bladeSegmentEnd(string $code, string $opening, string $directive, int $start): ?array
    {
        if (in_array(strtolower($directive), self::CSS_AT_RULES, true)) {
            return null;
        }

        $closing = match (true) {
            $opening === '{{' => '}}',
            $opening === '{!!' => '!!}',
            str_starts_with($opening, '<?') => '?>',
            $opening === '@php' => '@endphp',
            default => null,
        };

        if ($closing === null) {
            $closingPosition = $this->closingParenthesisPosition(code: $code, start: $start);

            return $closingPosition === null ? null : ['length' => $closingPosition - $start, 'closingLength' => 1];
        }

        $closingPosition = strpos($code, $closing, $start);

        if ($closingPosition === false) {
            return $closing === '?>' ? ['length' => strlen($code) - $start, 'closingLength' => 0] : null;
        }

        return ['length' => $closingPosition - $start, 'closingLength' => strlen($closing)];
    }

    private function closingParenthesisPosition(string $code, int $start): ?int
    {
        $depth = 1;
        $quote = null;
        $length = strlen($code);

        for ($position = $start; $position < $length; $position++) {
            $character = $code[$position];

            if ($quote !== null) {
                if ($character === '\\') {
                    $position++;
                } elseif ($character === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($character === '"' || $character === "'") {
                $quote = $character;
            } elseif ($character === '(') {
                $depth++;
            } elseif ($character === ')' && --$depth === 0) {
                return $position;
            }
        }

        return null;
    }

    private function importsFromUseDirective(string $expression): array
    {
        $expression = trim((string) preg_replace('/[()]/', '', $expression), " \t\r\n'\"");

        if (str_contains($expression, '{')) {
            return $this->importsFromUseStatements(code: "use {$expression};");
        }

        $segments = explode(',', $expression);
        $path = trim($segments[0], " \t\r\n'\"");
        $alias = isset($segments[1]) ? ' as '.trim($segments[1], " \t\r\n'\"") : '';

        return $this->importsFromUseStatements(code: "use {$path}{$alias};");
    }

    private function countCallsInTokens(array $tokens, array $imports, string $namespace): int
    {
        $count = 0;

        foreach (array_keys($tokens) as $index) {
            if ($this->isStaticModelAccessAt(tokens: $tokens, index: $index, imports: $imports, namespace: $namespace)
                || $this->isContainerResolvedModelAt(tokens: $tokens, index: $index, imports: $imports, namespace: $namespace)
                || $this->isNewModelAt(tokens: $tokens, index: $index, imports: $imports, namespace: $namespace)) {
                $count++;
            }
        }

        return $count;
    }

    private function isStaticModelAccessAt(array $tokens, int $index, array $imports, string $namespace): bool
    {
        if (! $this->isClassNameToken(token: $tokens[$index])
            || ! $this->tokenIs(tokens: $tokens, index: $index + 1, type: T_DOUBLE_COLON)
            || ! $this->tokenIs(tokens: $tokens, index: $index + 2, type: T_STRING)
            || $this->tokenText(tokens: $tokens, index: $index + 3) !== '('
            || in_array(strtolower($tokens[$index]->text), self::CLASS_REFERENCE_KEYWORDS, true)) {
            return false;
        }

        $resolvedClass = $this->resolveClassName(name: $tokens[$index]->text, imports: $imports, namespace: $namespace);
        $method = $tokens[$index + 2]->text;

        if ($this->isModelClass(resolvedClass: $resolvedClass)) {
            return ! in_array($method, self::MODEL_WIRING_METHODS, true);
        }

        if (! in_array($resolvedClass, self::QUERY_BUILDER_FACADES, true)) {
            return false;
        }

        if ($method !== self::CONNECTION_METHOD) {
            return in_array($method, self::QUERY_BUILDER_METHODS, true);
        }

        $closingIndex = $this->closingParenthesisIndex(tokens: $tokens, openingIndex: $index + 3);

        return $closingIndex !== null
            && $this->isObjectOperator(tokens: $tokens, index: $closingIndex + 1)
            && in_array($this->tokenText(tokens: $tokens, index: $closingIndex + 2), self::QUERY_BUILDER_METHODS, true);
    }

    private function isContainerResolvedModelAt(array $tokens, int $index, array $imports, string $namespace): bool
    {
        $token = $tokens[$index];

        if (! $token->is([T_STRING, T_NAME_FULLY_QUALIFIED])
            || ! in_array(strtolower(ltrim($token->text, '\\')), self::CONTAINER_RESOLVER_FUNCTIONS, true)
            || ($index > 0 && $tokens[$index - 1]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW]))
            || $this->tokenText(tokens: $tokens, index: $index + 1) !== '('
            || ! isset($tokens[$index + 2])
            || ! $this->isClassNameToken(token: $tokens[$index + 2])
            || ! $this->tokenIs(tokens: $tokens, index: $index + 3, type: T_DOUBLE_COLON)
            || ! $this->tokenIs(tokens: $tokens, index: $index + 4, type: T_CLASS)) {
            return false;
        }

        return $this->isModelClass(resolvedClass: $this->resolveClassName(name: $tokens[$index + 2]->text, imports: $imports, namespace: $namespace));
    }

    private function isNewModelAt(array $tokens, int $index, array $imports, string $namespace): bool
    {
        return $tokens[$index]->is(T_NEW)
            && isset($tokens[$index + 1])
            && $this->isClassNameToken(token: $tokens[$index + 1])
            && $this->isModelClass(resolvedClass: $this->resolveClassName(name: $tokens[$index + 1]->text, imports: $imports, namespace: $namespace));
    }

    private function closingParenthesisIndex(array $tokens, int $openingIndex): ?int
    {
        $depth = 0;
        $tokenCount = count($tokens);

        for ($index = $openingIndex; $index < $tokenCount; $index++) {
            if ($tokens[$index]->text === '(') {
                $depth++;
            } elseif ($tokens[$index]->text === ')' && --$depth === 0) {
                return $index;
            }
        }

        return null;
    }

    private function isClassNameToken(PhpToken $token): bool
    {
        return $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]);
    }

    private function isObjectOperator(array $tokens, int $index): bool
    {
        return isset($tokens[$index]) && $tokens[$index]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]);
    }

    private function tokenIs(array $tokens, int $index, int $type): bool
    {
        return isset($tokens[$index]) && $tokens[$index]->is($type);
    }

    private function tokenText(array $tokens, int $index): string
    {
        return isset($tokens[$index]) ? $tokens[$index]->text : '';
    }

    private function tokensWithoutComments(string $code): array
    {
        return array_values(array_filter(
            PhpToken::tokenize($code),
            fn (PhpToken $token): bool => ! $token->is([T_COMMENT, T_DOC_COMMENT])
        ));
    }

    private function tokensWithoutWhitespace(array $tokens): array
    {
        return array_values(array_filter($tokens, fn (PhpToken $token): bool => ! $token->is(T_WHITESPACE)));
    }

    private function tokensText(array $tokens): string
    {
        return implode('', array_map(fn (PhpToken $token): string => $token->text, $tokens));
    }

    private function importsFromUseStatements(string $code): array
    {
        $imports = [];

        preg_match_all('/^\s*use\s+(?!function\b|const\b)([A-Za-z_\\\\][^;()]*?)\s*;/m', $code, $statements);

        foreach ($statements[1] as $statement) {
            $prefix = '';
            $members = $statement;

            if (preg_match('/^(.*?)\\\\?\{(.*)\}$/s', $statement, $group) === 1) {
                $prefix = trim($group[1], '\\ ').'\\';
                $members = $group[2];
            }

            foreach (explode(',', $members) as $member) {
                $parts = preg_split('/\s+as\s+/i', trim($member));

                if ($parts[0] === '') {
                    continue;
                }

                $className = ltrim($prefix.$parts[0], '\\');
                $imports[$parts[1] ?? $this->shortName(className: $className)] = $className;
            }
        }

        return $imports;
    }

    private function resolveClassName(string $name, array $imports, string $namespace): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }

        $firstSegment = explode('\\', $name)[0];

        if (isset($imports[$firstSegment])) {
            return $imports[$firstSegment].substr($name, strlen($firstSegment));
        }

        return $namespace === '' ? $name : $namespace.'\\'.$name;
    }

    private function isModelClass(string $resolvedClass): bool
    {
        return preg_match(self::MODEL_NAMESPACE_PATTERN, $resolvedClass) === 1;
    }

    private function shortName(string $className): string
    {
        $segments = explode('\\', $className);

        return end($segments);
    }

    private function scannedFiles(): Generator
    {
        $root = dirname(__DIR__, 3);

        foreach (self::PHP_ROOTS as $directory) {
            yield from $this->filesUnder(root: $root, directory: $directory, bladeOnly: false);
        }

        foreach (self::BLADE_ROOTS as $directory) {
            yield from $this->filesUnder(root: $root, directory: $directory, bladeOnly: true);
        }

        foreach (glob($root.'/Modules/*', GLOB_ONLYDIR) ?: [] as $modulePath) {
            foreach (glob($modulePath.'/*', GLOB_ONLYDIR) ?: [] as $moduleDirectory) {
                $directoryName = basename($moduleDirectory);
                $relativeDirectory = substr($moduleDirectory, strlen($root) + 1);

                if ($directoryName === 'resources') {
                    yield from $this->filesUnder(root: $root, directory: $relativeDirectory, bladeOnly: true);
                } elseif (! in_array($directoryName, self::MODULE_DIRECTORIES_NOT_SCANNED_FOR_PHP, true)) {
                    yield from $this->filesUnder(root: $root, directory: $relativeDirectory, bladeOnly: false);
                }
            }
        }
    }

    private function filesUnder(string $root, string $directory, bool $bladeOnly): Generator
    {
        if (! is_dir($root.'/'.$directory)) {
            return;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS)
        );

        $ignoredFiles = $this->gitIgnoredFiles(root: $root);

        foreach ($files as $file) {
            $relativePath = substr($file->getPathname(), strlen($root) + 1);

            if (! isset($ignoredFiles[$relativePath]) && $this->isScannable(relativePath: $relativePath, bladeOnly: $bladeOnly)) {
                yield $relativePath => $file->getPathname();
            }
        }
    }

    private function gitIgnoredFiles(string $root): array
    {
        if ($this->gitIgnoredFiles !== null) {
            return $this->gitIgnoredFiles;
        }

        $scannedRoots = implode(' ', [...self::PHP_ROOTS, ...self::BLADE_ROOTS, 'Modules']);
        $output = (string) shell_exec('git -C '.escapeshellarg($root).' ls-files --others --ignored --exclude-standard -- '.$scannedRoots.' 2>/dev/null');

        return $this->gitIgnoredFiles = array_flip(array_filter(explode("\n", $output)));
    }

    private function isScannable(string $relativePath, bool $bladeOnly): bool
    {
        return str_ends_with($relativePath, '.php')
            && (! $bladeOnly || str_ends_with($relativePath, '.blade.php'))
            && preg_match(self::SERVICE_LAYER_PATTERN, $relativePath) !== 1
            && preg_match(self::DEPENDENCY_DIRECTORY_PATTERN, $relativePath) !== 1;
    }
}
