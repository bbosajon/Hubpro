<?php

namespace Tests\Unit;

use App\Models\Brand;
use App\Services\BaseService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class BaseServiceListQueryStringTest extends TestCase
{
    use InteractsWithApiTestEnvironment;

    private function queryString(?string $searchValue = null, ?string $sortBy = null, array $filters = []): array
    {
        $service = new class(new Brand) extends BaseService
        {
            public function expose(?string $searchValue, ?string $sortBy, array $filters): array
            {
                return $this->listQueryString($searchValue, $sortBy, $filters);
            }
        };

        return $service->expose($searchValue, $sortBy, $filters);
    }

    public function test_array_filters_survive(): void
    {
        $result = $this->queryString(filters: ['status' => [1, 2], 'brand' => 'x']);

        $this->assertSame([1, 2], $result['status']);
        $this->assertSame('x', $result['brand']);
    }

    public function test_primary_key_scoping_is_never_carried_into_page_links(): void
    {
        $result = $this->queryString(filters: ['id' => [1, 2, 3], 'status' => [1, 2]]);

        $this->assertArrayNotHasKey('id', $result);
        $this->assertSame([1, 2], $result['status']);
    }

    public function test_search_and_sort_are_kept_as_fallback(): void
    {
        $result = $this->queryString(searchValue: 'shoe', sortBy: 'newest');

        $this->assertSame(['searchValue' => 'shoe', 'sortBy' => 'newest'], $result);
    }

    public function test_null_empty_and_non_scalar_values_are_dropped(): void
    {
        $result = $this->queryString(filters: ['a' => null, 'b' => [], 'c' => [new \stdClass], 'd' => new \stdClass, 'e' => 0]);

        $this->assertSame(['e' => 0], $result);
    }
}
