<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Http\Controllers\Admin\AdvancedSearchController;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class SourceRouteParametersTest extends TestCase
{
    use InteractsWithApiTestEnvironment;

    private const ROUTE = 'vendor.retail.coupon.index';

    private const ROW_ROUTE = 'vendor.wholesale.coupon.index';

    public function test_constant_route_parameters_join_the_row_parameters_and_never_drop_a_row(): void
    {
        $items = $this->mapRows(source: [
            'route' => self::ROUTE,
            'route_parameters' => ['searchValue' => 'code'],
            'route_parameter_constants' => ['method' => 'digital'],
        ], rows: [(object) ['id' => 1, 'title' => 'First', 'code' => 'ABC']]);

        $this->assertSame([$this->relativeRoute(name: self::ROUTE, parameters: ['searchValue' => 'ABC', 'method' => 'digital'])], array_column($items, 'uri'));
    }

    public function test_a_missing_row_parameter_still_drops_the_row_when_constants_are_set(): void
    {
        $items = $this->mapRows(source: [
            'route' => self::ROUTE,
            'route_parameters' => ['searchValue' => 'code'],
            'route_parameter_constants' => ['method' => 'digital'],
        ], rows: [(object) ['id' => 1, 'title' => 'No code', 'code' => null]]);

        $this->assertSame([], $items);
    }

    public function test_the_keyword_parameter_can_name_any_query_string_key(): void
    {
        foreach (['search', 'searchValue', 'search_auction_id'] as $keywordParameter) {
            $items = $this->mapRows(source: [
                'route' => self::ROUTE,
                'route_parameters' => [],
                'route_parameter_constants' => ['method' => 'digital'],
                'keyword_parameter' => $keywordParameter,
            ], rows: [(object) ['id' => 1, 'title' => 'First']], keyword: 'blue shirt');

            $this->assertSame(
                [$this->relativeRoute(name: self::ROUTE, parameters: ['method' => 'digital', $keywordParameter => 'blue shirt'])],
                array_column($items, 'uri'),
                $keywordParameter,
            );
        }
    }

    public function test_a_row_route_replaces_the_source_route_for_the_rows_it_matches(): void
    {
        $items = $this->mapRows(source: [
            'route' => self::ROUTE,
            'route_parameters' => ['searchValue' => 'id'],
            'row_routes' => [
                [
                    'when' => ['added_by' => 'admin'],
                    'route' => self::ROW_ROUTE,
                    'route_parameters' => ['searchValue' => 'code'],
                    'route_parameter_constants' => ['tab' => 'shared'],
                ],
            ],
        ], rows: [
            (object) ['id' => 7, 'title' => 'Own', 'code' => 'OWN7', 'added_by' => 'seller'],
            (object) ['id' => 8, 'title' => 'Shared', 'code' => 'SHARED8', 'added_by' => 'admin'],
        ]);

        $this->assertSame([
            $this->relativeRoute(name: self::ROUTE, parameters: ['searchValue' => 7]),
            $this->relativeRoute(name: self::ROW_ROUTE, parameters: ['searchValue' => 'SHARED8', 'tab' => 'shared']),
        ], array_column($items, 'uri'));
    }

    private function mapRows(array $source, array $rows, string $keyword = ''): array
    {
        $controller = app(AdvancedSearchController::class);
        $source = [...$source, 'title' => ['title'], 'image' => null, 'image_type' => 'backend-basic', 'business_module' => 'retail'];

        return (fn (): array => $this->mapSourceRows(type: 'probe', source: $source, rows: $rows, keyword: $keyword))->call($controller);
    }

    private function relativeRoute(string $name, array $parameters): string
    {
        return ltrim(route($name, $parameters, false), '/');
    }
}
