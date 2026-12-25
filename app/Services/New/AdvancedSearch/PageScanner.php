<?php

namespace App\Services\New\AdvancedSearch;

use App\Enums\BusinessModule;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;

class PageScanner
{
    public const ISSUE_UNTITLED = 'untitled';

    public const ISSUE_UNRESOLVED_VIEW = 'unresolved_view';

    public const ISSUE_UNRESOLVED_TITLE_VARIABLE = 'unresolved_title_variable';

    private const PANELS = [
        AdvancedSearchService::PANEL_ADMIN => ['uri_prefix' => 'admin/', 'route_prefix' => 'admin.', 'guard' => 'admin'],
        AdvancedSearchService::PANEL_VENDOR => ['uri_prefix' => 'vendor/', 'route_prefix' => 'vendor.', 'guard' => 'seller'],
    ];

    private const PAGE_METHOD = 'GET';

    private const MATCH_ROOT = 'http://localhost/';

    private const API_MIDDLEWARE = 'api';

    private const AJAX_FRAGMENT = 'ajax';

    private const LAYOUT_VIEW_PREFIX = 'layouts.';

    private const MAX_INCLUDE_DEPTH = 4;

    private const MAX_DELEGATION_DEPTH = 2;

    private const VIEW_ARGUMENT_LENGTH = 300;

    private const MAX_PAGES_PER_HEADING = 3;

    private const MIN_HEADING_LENGTH = 3;

    private const MAX_HEADING_LENGTH = 60;

    private const MAX_HEADING_WORDS = 6;

    private const BLADE_COMMENT_PATTERN = '/\{\{--.*?--\}\}/s';

    private const EXTENDS_PATTERN = '/@extends\s*\(/';

    private const TITLE_SECTION_PATTERN = '/@section\s*\(\s*[\'"]title[\'"]\s*,(.*?)\)\s*$/m';

    private const TRANSLATE_PATTERN = '/\btranslate\(\s*(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\$]|\\\\.)*)")\s*[,)]/';

    private const HEADING_TAG_PATTERN = '/<(h[1-6])\b[^>]*>(.*?)<\/\1>/si';

    private const TITLE_CLASS_PATTERN = '/<(\w+)\b([^>]*\bclass\s*=\s*"[^"]*\b(?:card-title|modal-title|page-header-title|nav-link)\b[^"]*"[^>]*)>(.*?)<\/\1>/si';

    private const HREF_PATTERN = '/\bhref\s*=\s*"([^"]*)"/i';

    private const HREF_ROUTE_PATTERN = '/\broute\(\s*[\'"]([^\'"]+)[\'"]/';

    private const INCLUDE_PATTERN = '/@include(?:If)?\s*\(\s*[\'"]([^\'"]+)[\'"]|@includeWhen\s*\([^,]+,\s*[\'"]([^\'"]+)[\'"]/';

    private const VIEW_CALL_PATTERN = '/\b(?:view|View::make)\s*\(/';

    private const STRING_LITERAL_PATTERN = '/[\'"]([\w\-.:\/]+)[\'"]/';

    private const CLASS_CONSTANT_PATTERN = '/\b(?:self|static)::([A-Z_][A-Z0-9_]*)\b/';

    private const DELEGATED_CALL_PATTERN = '/return\s+\$this->(\w+)\s*\(/';

    private const PLACEHOLDER_PATTERN = '/:\w/';

    private const PRINTED_VARIABLE_PATTERN = '/\{\{\s*\$(\w+)\s*(?:\?\?[^}]*)?\}\}/';

    private const TITLE_VARIABLE_PATTERN = '/^\s*\$(\w+)\s*(?:\?\?.*)?$/s';

    private const ARRAY_KEY_ASSIGNMENT_PATTERN = '/[\'"]%s[\'"]\s*=>\s*/';

    private const VARIABLE_ASSIGNMENT_PATTERN = '/\$%s\s*=(?![=>])\s*/';

    private const OWN_METHOD_CALL_PATTERN = '/\$this->(\w+)\s*\(/';

    private const PROPERTY_METHOD_CALL_PATTERN = '/\$this->(\w+)->(\w+)\s*\(/';

    private const LOCAL_VARIABLE_PATTERN = '/\$(\w+)/';

    private const THIS_VARIABLE = 'this';

    private const QUOTED_STRING_PATTERN = '/\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"/s';

    private const CONCATENATION_OPERATOR = '.';

    private const MAX_VARIABLE_HOPS = 1;

    private const MODULE_CONTROLLER_PATTERN = '/^Modules\\\\([^\\\\]+)\\\\/';

    private const PRINTED_ARRAY_ITEM_PATTERN = '/\{\{\s*\$(\w+)\[\s*[\'"](\w+)[\'"]\s*\]\s*\}\}/';

    private const FOREACH_LITERAL_PATTERN = '/@foreach\s*\(\s*(\[.*?\])\s+as\s+\$%s\s*\)/s';

    private const LITERAL_ITEM_TRANSLATION_PATTERN = '/[\'"]%s[\'"]\s*=>\s*(translate\(\s*(?:\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")\s*[,)])/';

    private const CONFIRMATION_HEADING_PATTERN = '/^(?:want to|are you sure|do you want)\b/i';

    private const RECORD_INPUT_PATTERN = '/(?:\$request\s*\[\s*[\'"](?:id|slug)[\'"]\s*\]|\$request->(?:input|query|get|route)\(\s*[\'"](?:id|slug)[\'"]|\brequest\(\s*[\'"](?:id|slug)[\'"])/';

    private array $viewFiles = [];

    private array $headingsByView = [];

    public function scanPanel(string $panel, array $knownUris = [], array $excludedUris = []): array
    {
        $settings = self::PANELS[$panel] ?? self::PANELS[AdvancedSearchService::PANEL_ADMIN];
        $knownUris = array_values(array_filter($knownUris, fn (string $uri): bool => Str::startsWith($uri, $settings['uri_prefix']) && ! str_contains($uri, '?')));
        $pages = [];
        $issues = [];

        foreach ($this->getPageRoutes(settings: $settings, knownUris: $knownUris) as $uri => $route) {
            if (in_array($uri, $excludedUris, true) || $this->isRecordPage(route: $route)) {
                continue;
            }

            $functions = [];
            $view = $this->findReturnedView(route: $route, functions: $functions);

            if ($view === null) {
                if ($this->isDeclaredAsView(route: $route)) {
                    $issues[] = ['uri' => $uri, 'route' => $route->getName(), 'issue' => self::ISSUE_UNRESOLVED_VIEW];
                }

                continue;
            }

            $content = $this->readView(file: $view);

            if (preg_match(self::EXTENDS_PATTERN, $content) !== 1) {
                continue;
            }

            $functions = $this->withCalledMethods(functions: $functions);
            $viewHeadings = $this->getViewHeadings(file: $view, routeName: (string) $route->getName(), depth: 0, visited: []);
            $headings = [...$viewHeadings['keys'], ...$this->resolveHeadingVariables(variables: $viewHeadings['variables'], functions: $functions, viewContent: $content)];
            $pageTitle = $this->getPageTitle(content: $content);
            $title = $pageTitle['key'];

            if ($title === null && $pageTitle['variable'] !== null) {
                $resolved = $this->resolveVariableKeys(variable: $pageTitle['variable'], functions: $functions, viewContent: $content);

                if ($resolved === null) {
                    $issues[] = ['uri' => $uri, 'route' => $route->getName(), 'issue' => self::ISSUE_UNRESOLVED_TITLE_VARIABLE, 'variable' => $pageTitle['variable']];
                }

                $title = $resolved['titles'][0] ?? null;
                $headings = [...$headings, ...($resolved['keys'] ?? [])];
            }

            $headings = $this->uniqueIgnoringCase(texts: array_filter($headings, fn (string $heading): bool => $this->isMeaningfulHeading(heading: $heading)));
            $title ??= $headings[0] ?? null;
            $isKnownUri = in_array($uri, $knownUris, true);

            if ($title === null && ! $isKnownUri) {
                $issues[] = ['uri' => $uri, 'route' => $route->getName(), 'issue' => self::ISSUE_UNTITLED];

                continue;
            }

            $pages[] = [
                'uri' => $uri,
                'route' => (string) $route->getName(),
                'title' => (string) $title,
                'headings' => array_values(array_filter($headings, fn (string $heading): bool => mb_strtolower($heading) !== mb_strtolower((string) $title))),
                'business_module' => $this->resolveBusinessModule(route: $route),
            ];
        }

        return ['pages' => $this->dropCommonHeadings(pages: $pages), 'issues' => $issues];
    }

    private function getPageRoutes(array $settings, array $knownUris): array
    {
        $routes = [];

        foreach (Route::getRoutes()->getRoutesByMethod()[self::PAGE_METHOD] ?? [] as $route) {
            $uri = $route->uri();
            $middleware = $route->middleware();

            if (! Str::startsWith($uri, $settings['uri_prefix'])
                || ! Str::startsWith((string) $route->getName(), $settings['route_prefix'])
                || ! in_array($settings['guard'], $middleware, true)
                || in_array(self::API_MIDDLEWARE, $middleware, true)
                || Str::contains(Str::lower($uri.' '.$route->getActionName()), self::AJAX_FRAGMENT)) {
                continue;
            }

            $pageUri = str_contains($uri, '{') ? $this->findKnownUri(route: $route, knownUris: $knownUris) : $uri;

            if ($pageUri !== null) {
                $routes[$pageUri] ??= $route;
            }
        }

        ksort($routes);

        return $routes;
    }

    private function findKnownUri(RegisteredRoute $route, array $knownUris): ?string
    {
        foreach ($knownUris as $knownUri) {
            if ($route->matches(Request::create(self::MATCH_ROOT.$knownUri))) {
                return $knownUri;
            }
        }

        return null;
    }

    private function findReturnedView(RegisteredRoute $route, array &$functions): ?string
    {
        $function = $this->getActionReflection(route: $route);

        return $function === null ? null : $this->findViewInFunction(function: $function, depth: 0, functions: $functions);
    }

    private function getActionReflection(RegisteredRoute $route): ?ReflectionFunctionAbstract
    {
        $action = $route->getAction();

        if (($action['uses'] ?? null) instanceof Closure) {
            return new ReflectionFunction($action['uses']);
        }

        if (! is_string($action['controller'] ?? null)) {
            return null;
        }

        [$controllerClass, $method] = Str::parseCallback($action['controller'], '__invoke');

        return class_exists($controllerClass) && method_exists($controllerClass, $method)
            ? new ReflectionMethod($controllerClass, $method)
            : null;
    }

    private function findViewInFunction(ReflectionFunctionAbstract $function, int $depth, array &$functions): ?string
    {
        $functions[] = $function;
        $body = $this->getFunctionSource(function: $function);

        preg_match_all(self::VIEW_CALL_PATTERN, $body, $calls, PREG_OFFSET_CAPTURE);
        $defaultView = null;

        foreach ($calls[0] as [$call, $offset]) {
            $defaultView = $this->resolveViewArgument(arguments: substr($body, $offset + strlen($call), self::VIEW_ARGUMENT_LENGTH), function: $function) ?? $defaultView;
        }

        if ($defaultView !== null) {
            return $defaultView;
        }

        if ($depth >= self::MAX_DELEGATION_DEPTH || ! $function instanceof ReflectionMethod) {
            return null;
        }

        preg_match_all(self::DELEGATED_CALL_PATTERN, $body, $delegations);
        $class = $function->getDeclaringClass();

        foreach (array_unique($delegations[1]) as $methodName) {
            if ($methodName !== $function->getName() && $class->hasMethod($methodName)) {
                $view = $this->findViewInFunction(function: $class->getMethod($methodName), depth: $depth + 1, functions: $functions);

                if ($view !== null) {
                    return $view;
                }
            }
        }

        return null;
    }

    private function resolveViewArgument(string $arguments, ReflectionFunctionAbstract $function): ?string
    {
        if ($function instanceof ReflectionMethod && preg_match(self::CLASS_CONSTANT_PATTERN, $arguments, $constant, PREG_OFFSET_CAPTURE) === 1
            && $constant[0][1] < (strpos($arguments, ',') ?: PHP_INT_MAX)) {
            $value = $function->getDeclaringClass()->getConstant($constant[1][0]);

            if (is_string($value) && $this->findViewFile(view: $value) !== null) {
                return $this->findViewFile(view: $value);
            }
        }

        preg_match_all(self::STRING_LITERAL_PATTERN, $arguments, $literals);

        foreach ($literals[1] as $literal) {
            $file = $this->findViewFile(view: $literal);

            if ($file !== null) {
                return $file;
            }
        }

        return null;
    }

    private function isRecordPage(RegisteredRoute $route): bool
    {
        if (str_contains($route->uri(), '{')) {
            return false;
        }

        $function = $this->getActionReflection(route: $route);

        return $function !== null && preg_match(self::RECORD_INPUT_PATTERN, $this->getFunctionSource(function: $function)) === 1;
    }

    private function isDeclaredAsView(RegisteredRoute $route): bool
    {
        $function = $this->getActionReflection(route: $route);
        $type = $function?->getReturnType();
        $names = match (true) {
            $type instanceof ReflectionNamedType => [$type->getName()],
            $type instanceof ReflectionUnionType => array_map(fn (ReflectionNamedType $named): string => $named->getName(), $type->getTypes()),
            default => [],
        };

        foreach ($names as $name) {
            if (Str::endsWith($name, ['\\View', '\\Contracts\\View\\View'])) {
                return true;
            }
        }

        return false;
    }

    private function getViewHeadings(string $file, string $routeName, int $depth, array $visited): array
    {
        $headings = ['keys' => [], 'variables' => []];

        if (isset($visited[$file]) || $depth > self::MAX_INCLUDE_DEPTH) {
            return $headings;
        }

        $visited[$file] = true;
        $content = $this->readView(file: $file);
        $headings = $this->headingsByView[$file.'|'.$routeName] ??= $this->extractHeadings(content: $content, routeName: $routeName);

        preg_match_all(self::INCLUDE_PATTERN, $content, $includes, PREG_SET_ORDER);

        foreach ($includes as $include) {
            $view = $include[1] !== '' ? $include[1] : ($include[2] ?? '');
            $includedFile = Str::startsWith($view, self::LAYOUT_VIEW_PREFIX) ? null : $this->findViewFile(view: $view);

            if ($includedFile !== null) {
                $included = $this->getViewHeadings(file: $includedFile, routeName: $routeName, depth: $depth + 1, visited: $visited);
                $headings = ['keys' => [...$headings['keys'], ...$included['keys']], 'variables' => [...$headings['variables'], ...$included['variables']]];
            }
        }

        return ['keys' => array_values(array_unique($headings['keys'])), 'variables' => array_values(array_unique($headings['variables']))];
    }

    private function extractHeadings(string $content, string $routeName): array
    {
        $fragments = [];

        preg_match_all(self::HEADING_TAG_PATTERN, $content, $tags, PREG_SET_ORDER);

        foreach ($tags as $tag) {
            $fragments[] = $tag[2];
        }

        preg_match_all(self::TITLE_CLASS_PATTERN, $content, $elements, PREG_SET_ORDER);

        foreach ($elements as [, $tagName, $attributes, $inner]) {
            if (strtolower($tagName) !== 'a' || $this->isOwnTabLink(attributes: $attributes, routeName: $routeName)) {
                $fragments[] = $inner;
            }
        }

        $keys = [];
        $variables = [];

        foreach ($fragments as $fragment) {
            $keys = [...$keys, ...$this->extractTranslationKeys(source: $fragment), ...$this->getLoopLiteralKeys(fragment: $fragment, content: $content)];

            preg_match_all(self::PRINTED_VARIABLE_PATTERN, $fragment, $printed);
            $variables = [...$variables, ...$printed[1]];
        }

        return ['keys' => array_values(array_unique($keys)), 'variables' => array_values(array_unique($variables))];
    }

    private function getLoopLiteralKeys(string $fragment, string $content): array
    {
        preg_match_all(self::PRINTED_ARRAY_ITEM_PATTERN, $fragment, $items, PREG_SET_ORDER);
        $keys = [];

        foreach ($items as [, $variable, $key]) {
            if (preg_match(sprintf(self::FOREACH_LITERAL_PATTERN, preg_quote($variable, '/')), $content, $loop) !== 1) {
                continue;
            }

            preg_match_all(sprintf(self::LITERAL_ITEM_TRANSLATION_PATTERN, preg_quote($key, '/')), $loop[1], $translations);
            $keys = [...$keys, ...$this->extractTranslationKeys(source: implode(' ', $translations[1]))];
        }

        return $keys;
    }

    private function withCalledMethods(array $functions): array
    {
        $related = $functions;

        foreach ($functions as $function) {
            if (! $function instanceof ReflectionMethod) {
                continue;
            }

            preg_match_all(self::OWN_METHOD_CALL_PATTERN, $this->getFunctionSource(function: $function), $calls);
            $class = $function->getDeclaringClass();

            foreach (array_unique($calls[1]) as $methodName) {
                if ($class->hasMethod($methodName)) {
                    $related[] = $class->getMethod($methodName);
                }
            }
        }

        $unique = [];

        foreach ($related as $function) {
            $unique[($function instanceof ReflectionMethod ? $function->getDeclaringClass()->getName().'::' : '').$function->getName()] ??= $function;
        }

        return array_values($unique);
    }

    private function resolveHeadingVariables(array $variables, array $functions, string $viewContent): array
    {
        $keys = [];

        foreach ($variables as $variable) {
            $keys = [...$keys, ...($this->resolveVariableKeys(variable: $variable, functions: $functions, viewContent: $viewContent)['keys'] ?? [])];
        }

        return $keys;
    }

    private function resolveVariableKeys(string $variable, array $functions, string $viewContent): ?array
    {
        $sources = [['source' => $viewContent, 'function' => null, 'is_view_data' => false]];

        foreach ($functions as $function) {
            $sources[] = ['source' => $this->getFunctionSource(function: $function), 'function' => $function, 'is_view_data' => true];
        }

        $isAssigned = false;
        $keys = [];
        $titles = [];

        foreach ($sources as ['source' => $source, 'function' => $function, 'is_view_data' => $isViewData]) {
            foreach ($this->findAssignedExpressions(source: $source, variable: $variable, isViewData: $isViewData) as $expression) {
                $isAssigned = true;
                $expressionKeys = $this->resolveExpressionKeys(expression: $expression, source: $source, function: $function, hops: 0);
                $keys = [...$keys, ...$expressionKeys];

                if (! $this->isConcatenation(expression: $expression)) {
                    $titles = [...$titles, ...$expressionKeys];
                }
            }
        }

        return $isAssigned ? ['keys' => array_values(array_unique($keys)), 'titles' => array_values(array_unique($titles))] : null;
    }

    private function isConcatenation(string $expression): bool
    {
        return str_contains((string) preg_replace(self::QUOTED_STRING_PATTERN, '', $expression), self::CONCATENATION_OPERATOR);
    }

    private function findAssignedExpressions(string $source, string $variable, bool $isViewData): array
    {
        $patterns = [sprintf(self::VARIABLE_ASSIGNMENT_PATTERN, preg_quote($variable, '/'))];

        if ($isViewData) {
            $patterns[] = sprintf(self::ARRAY_KEY_ASSIGNMENT_PATTERN, preg_quote($variable, '/'));
        }

        $expressions = [];

        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE);

            foreach ($matches[0] as [$match, $offset]) {
                $expressions[] = $this->readExpression(source: $source, offset: $offset + strlen($match));
            }
        }

        return $expressions;
    }

    private function resolveExpressionKeys(string $expression, string $source, ?ReflectionFunctionAbstract $function, int $hops): array
    {
        $keys = $this->extractTranslationKeys(source: $expression);

        if ($function instanceof ReflectionMethod) {
            $keys = [...$keys, ...$this->getCalledMethodKeys(expression: $expression, function: $function)];
        }

        if ($hops >= self::MAX_VARIABLE_HOPS) {
            return $keys;
        }

        preg_match_all(self::LOCAL_VARIABLE_PATTERN, $expression, $variables);

        foreach (array_unique(array_diff($variables[1], [self::THIS_VARIABLE])) as $localVariable) {
            foreach ($this->findAssignedExpressions(source: $source, variable: $localVariable, isViewData: false) as $localExpression) {
                $keys = [...$keys, ...$this->resolveExpressionKeys(expression: $localExpression, source: $source, function: $function, hops: $hops + 1)];
            }
        }

        return $keys;
    }

    private function getCalledMethodKeys(string $expression, ReflectionMethod $function): array
    {
        $class = $function->getDeclaringClass();
        $keys = [];

        preg_match_all(self::OWN_METHOD_CALL_PATTERN, $expression, $ownCalls);

        foreach (array_unique($ownCalls[1]) as $methodName) {
            if ($class->hasMethod($methodName)) {
                $keys = [...$keys, ...$this->extractTranslationKeys(source: $this->getFunctionSource(function: $class->getMethod($methodName)))];
            }
        }

        preg_match_all(self::PROPERTY_METHOD_CALL_PATTERN, $expression, $propertyCalls, PREG_SET_ORDER);

        foreach ($propertyCalls as [, $property, $methodName]) {
            $type = $class->hasProperty($property) ? $class->getProperty($property)->getType() : null;
            $propertyClass = $type instanceof ReflectionNamedType ? $type->getName() : null;

            if ($propertyClass !== null && method_exists($propertyClass, $methodName)) {
                $keys = [...$keys, ...$this->extractTranslationKeys(source: $this->getFunctionSource(function: new ReflectionMethod($propertyClass, $methodName)))];
            }
        }

        return $keys;
    }

    private function readExpression(string $source, int $offset): string
    {
        $depth = 0;
        $quote = null;
        $length = strlen($source);

        for ($index = $offset; $index < $length; $index++) {
            $character = $source[$index];

            if ($quote !== null) {
                if ($character === '\\') {
                    $index++;
                } elseif ($character === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($character === "'" || $character === '"') {
                $quote = $character;
            } elseif (str_contains('([{', $character)) {
                $depth++;
            } elseif (str_contains(')]}', $character)) {
                if ($depth === 0) {
                    break;
                }

                $depth--;
            } elseif (($character === ',' || $character === ';') && $depth === 0) {
                break;
            }
        }

        return substr($source, $offset, $index - $offset);
    }

    private function isOwnTabLink(string $attributes, string $routeName): bool
    {
        if (preg_match(self::HREF_PATTERN, $attributes, $href) !== 1) {
            return true;
        }

        $target = trim($href[1]);

        if ($target === '' || str_starts_with($target, '#') || str_starts_with($target, 'javascript')) {
            return true;
        }

        return preg_match(self::HREF_ROUTE_PATTERN, $target, $route) === 1 && $route[1] === $routeName;
    }

    private function isMeaningfulHeading(string $heading): bool
    {
        $length = mb_strlen($heading);

        return $length >= self::MIN_HEADING_LENGTH
            && $length <= self::MAX_HEADING_LENGTH
            && count(explode(' ', $heading)) <= self::MAX_HEADING_WORDS
            && ! str_contains($heading, '?')
            && preg_match(self::PLACEHOLDER_PATTERN, $heading) !== 1
            && preg_match(self::CONFIRMATION_HEADING_PATTERN, $heading) !== 1;
    }

    private function getPageTitle(string $content): array
    {
        if (preg_match(self::TITLE_SECTION_PATTERN, $content, $section) !== 1) {
            return ['key' => null, 'variable' => null];
        }

        return [
            'key' => $this->extractTranslationKeys(source: $section[1])[0] ?? null,
            'variable' => preg_match(self::TITLE_VARIABLE_PATTERN, $section[1], $variable) === 1 ? $variable[1] : null,
        ];
    }

    private function extractTranslationKeys(string $source): array
    {
        preg_match_all(self::TRANSLATE_PATTERN, $source, $matches, PREG_SET_ORDER);

        return array_values(array_unique(array_filter(array_map(
            fn (array $match): string => trim(stripslashes($match[1] !== '' ? $match[1] : ($match[2] ?? ''))),
            $matches,
        ))));
    }

    private function dropCommonHeadings(array $pages): array
    {
        $pageCounts = array_count_values(array_merge(...array_map(fn (array $page): array => array_values(array_unique(array_map('mb_strtolower', $page['headings']))), $pages ?: [['headings' => []]])));

        return array_map(fn (array $page): array => [
            ...$page,
            'headings' => array_values(array_filter($page['headings'], fn (string $heading): bool => ($pageCounts[mb_strtolower($heading)] ?? 0) <= self::MAX_PAGES_PER_HEADING)),
        ], $pages);
    }

    private function uniqueIgnoringCase(array $texts): array
    {
        $unique = [];

        foreach ($texts as $text) {
            $unique[mb_strtolower($text)] ??= $text;
        }

        return array_values($unique);
    }

    private function resolveBusinessModule(RegisteredRoute $route): string
    {
        $routeModule = explode('.', (string) $route->getName())[1] ?? '';

        if (in_array($routeModule, BusinessModule::values(), true) && $routeModule !== BusinessModule::COMMON) {
            return $routeModule;
        }

        $controller = (string) $route->getControllerClass();

        if (preg_match(self::MODULE_CONTROLLER_PATTERN, $controller, $module) === 1 && in_array(mb_strtolower($module[1]), BusinessModule::values(), true)) {
            return mb_strtolower($module[1]);
        }

        return BusinessModule::COMMON;
    }

    private function findViewFile(string $view): ?string
    {
        if (array_key_exists($view, $this->viewFiles)) {
            return $this->viewFiles[$view];
        }

        try {
            $file = View::getFinder()->find($view);
        } catch (InvalidArgumentException) {
            $file = null;
        }

        return $this->viewFiles[$view] = $file;
    }

    private function readView(string $file): string
    {
        return (string) preg_replace(self::BLADE_COMMENT_PATTERN, '', (string) file_get_contents($file));
    }

    private function getFunctionSource(ReflectionFunctionAbstract $function): string
    {
        $file = $function->getFileName();

        if ($file === false) {
            return '';
        }

        $lines = file($file) ?: [];

        return implode('', array_slice($lines, $function->getStartLine() - 1, $function->getEndLine() - $function->getStartLine() + 1));
    }
}
