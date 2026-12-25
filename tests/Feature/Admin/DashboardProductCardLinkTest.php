<?php

namespace Tests\Feature\Admin;

use App\Models\Product;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DashboardProductCardLinkTest extends TestCase
{
    public static function sections(): array
    {
        return [
            'in-house products' => ['admin-views.system.partials._products', 'mostRatedProducts', 'topSellProduct', 'admin', 'in-house'],
            'vendor products' => ['admin-views.system.partials._vendor-products', 'vendorMostRatedProducts', 'vendorTopSellProduct', 'seller', 'vendor'],
        ];
    }

    #[Test]
    #[DataProvider('sections')]
    public function a_most_rated_product_card_opens_the_product_details(string $view, string $mostRatedKey, string $topSellingKey, string $addedBy, string $routeAddedBy): void
    {
        $product = (new Product)->forceFill([
            'id' => 987654,
            'name' => 'Rated probe product',
            'added_by' => $addedBy,
            'ratings_average' => 4.5,
            'reviews_count' => 2,
        ]);

        $html = view($view, [
            $mostRatedKey => collect([$product]),
            $topSellingKey => collect(),
        ])->render();

        $this->assertStringContainsString('href="'.route('admin.retail.products.view', ['addedBy' => $routeAddedBy, 'id' => 987654]).'"', $html);
        $this->assertStringNotContainsString('product_id=987654', $html);
    }
}
