<?php

namespace Tests\Feature\Product\PriorityOrdering;

final class PriorityOrderingCases
{
    public static function settings(): array
    {
        return [
            'featured / custom sorting off' => ['featured', [
                'featured_product_priority' => [
                    'custom_sorting_status' => 0,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item1', 'apple', 'item2upper', 'item2lower', 'item10'],
                'shop_grid' => ['item1', 'apple', 'item2upper', 'item2lower', 'item10'],
                'section' => ['item1', 'apple', 'item2upper', 'item2lower', 'item10'],
                'home_rail' => ['item1', 'apple', 'item2upper', 'item2lower', 'item10'],
            ]],
            'featured / sort by latest_created' => ['featured', [
                'featured_product_priority' => [
                    'sort_by' => 'latest_created',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item1', 'apple', 'item2upper', 'item2lower', 'item10'],
                'shop_grid' => ['item1', 'apple', 'item2upper', 'item2lower', 'item10'],
                'section' => ['item1', 'apple', 'item2upper', 'item2lower', 'item10'],
                'home_rail' => ['item1', 'apple', 'item2upper', 'item2lower', 'item10'],
            ]],
            'featured / sort by first_created' => ['featured', [
                'featured_product_priority' => [
                    'sort_by' => 'first_created',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item10', 'item2lower', 'item2upper', 'apple', 'item1'],
                'shop_grid' => ['item10', 'item2lower', 'item2upper', 'apple', 'item1'],
                'section' => ['item10', 'item2lower', 'item2upper', 'apple', 'item1'],
                'home_rail' => ['item10', 'item2lower', 'item2upper', 'apple', 'item1'],
            ]],
            'featured / sort by most_order' => ['featured', [
                'featured_product_priority' => [
                    'sort_by' => 'most_order',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    'item2lower',
                    ['item10', 'apple'],
                    'item1',
                    'item2upper',
                ],
                'shop_grid' => [
                    'item2lower',
                    ['item10', 'apple'],
                    'item1',
                    'item2upper',
                ],
                'section' => [
                    'item2lower',
                    ['item10', 'apple'],
                    'item1',
                    'item2upper',
                ],
                'home_rail' => [
                    'item2lower',
                    ['item10', 'apple'],
                    'item1',
                    'item2upper',
                ],
            ]],
            'featured / sort by reviews_count' => ['featured', [
                'featured_product_priority' => [
                    'sort_by' => 'reviews_count',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    ['item10', 'item1'],
                    ['item2lower', 'item2upper'],
                    'apple',
                ],
                'shop_grid' => [
                    ['item10', 'item1'],
                    ['item2lower', 'item2upper'],
                    'apple',
                ],
                'section' => [
                    ['item10', 'item1'],
                    ['item2lower', 'item2upper'],
                    'apple',
                ],
                'home_rail' => [
                    ['item10', 'item1'],
                    ['item2lower', 'item2upper'],
                    'apple',
                ],
            ]],
            'featured / sort by rating' => ['featured', [
                'featured_product_priority' => [
                    'sort_by' => 'rating',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    'item2upper',
                    ['item10', 'item2lower'],
                    'item1',
                    'apple',
                ],
                'shop_grid' => [
                    'item2upper',
                    ['item10', 'item2lower'],
                    'item1',
                    'apple',
                ],
                'section' => [
                    'item2upper',
                    ['item10', 'item2lower'],
                    'item1',
                    'apple',
                ],
                'home_rail' => [
                    'item2upper',
                    ['item10', 'item2lower'],
                    'item1',
                    'apple',
                ],
            ]],
            'featured / sort by a_to_z' => ['featured', [
                'featured_product_priority' => [
                    'sort_by' => 'a_to_z',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    'apple',
                    'item1',
                    'item10',
                    ['item2lower', 'item2upper'],
                ],
                'shop_grid' => [
                    'apple',
                    'item1',
                    'item10',
                    ['item2lower', 'item2upper'],
                ],
                'section' => [
                    'apple',
                    'item1',
                    'item10',
                    ['item2lower', 'item2upper'],
                ],
                'home_rail' => [
                    'apple',
                    'item1',
                    'item10',
                    ['item2lower', 'item2upper'],
                ],
            ]],
            'featured / sort by z_to_a' => ['featured', [
                'featured_product_priority' => [
                    'sort_by' => 'z_to_a',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    ['item2lower', 'item2upper'],
                    'item10',
                    'item1',
                    'apple',
                ],
                'shop_grid' => [
                    ['item2lower', 'item2upper'],
                    'item10',
                    'item1',
                    'apple',
                ],
                'section' => [
                    ['item2lower', 'item2upper'],
                    'item10',
                    'item1',
                    'apple',
                ],
                'home_rail' => [
                    ['item2lower', 'item2upper'],
                    'item10',
                    'item1',
                    'apple',
                ],
            ]],
            'featured / out of stock desc' => ['featured', [
                'featured_product_priority' => [
                    'out_of_stock_product' => 'desc',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['apple', 'item2upper', 'item10', 'item1', 'item2lower'],
                'shop_grid' => ['apple', 'item2upper', 'item10', 'item1', 'item2lower'],
                'section' => ['apple', 'item2upper', 'item10', 'item1', 'item2lower'],
                'home_rail' => ['apple', 'item2upper', 'item10', 'item1', 'item2lower'],
            ]],
            'featured / out of stock hide' => ['featured', [
                'featured_product_priority' => [
                    'out_of_stock_product' => 'hide',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['apple', 'item2upper', 'item10'],
                'shop_grid' => ['apple', 'item2upper', 'item10'],
                'section' => ['apple', 'item2upper', 'item10'],
                'home_rail' => ['apple', 'item2upper', 'item10'],
            ]],
            'featured / temporary close desc' => ['featured', [
                'featured_product_priority' => [
                    'temporary_close_sorting' => 'desc',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                ],
            ], [
                'storefront' => ['apple', 'item2lower', 'item10', 'item1', 'item2upper'],
                'shop_grid' => ['apple', 'item2lower', 'item10', 'item1', 'item2upper'],
                'section' => ['apple', 'item2lower', 'item10', 'item1', 'item2upper'],
                'home_rail' => ['apple', 'item2lower', 'item10', 'item1', 'item2upper'],
            ]],
            'featured / temporary close hide' => ['featured', [
                'featured_product_priority' => [
                    'temporary_close_sorting' => 'hide',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                ],
            ], [
                'storefront' => ['apple', 'item2lower', 'item10'],
                'shop_grid' => ['apple', 'item2lower', 'item10'],
                'section' => ['apple', 'item2lower', 'item10'],
                'home_rail' => ['apple', 'item2lower', 'item10'],
            ]],
            'top_rated / custom sorting off' => ['top_rated', [
                'top_rated_product_list_priority' => [
                    'custom_sorting_status' => 0,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                    'minimum_rating_point' => 'default',
                ],
            ], [
                'storefront' => ['item2upper', 'item10', 'item2lower', 'item1', 'banana'],
                'shop_grid' => ['item2upper', 'item10', 'item2lower', 'item1', 'banana'],
                'section' => ['item2upper', 'item10', 'item2lower', 'item1', 'banana'],
            ]],
            'top_rated / sort by latest_created' => ['top_rated', [
                'top_rated_product_list_priority' => [
                    'sort_by' => 'latest_created',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                    'minimum_rating_point' => 'default',
                ],
            ], [
                'storefront' => ['item1', 'banana', 'item2upper', 'item2lower', 'item10'],
                'shop_grid' => ['item1', 'banana', 'item2upper', 'item2lower', 'item10'],
                'section' => ['item1', 'banana', 'item2upper', 'item2lower', 'item10'],
            ]],
            'top_rated / sort by first_created' => ['top_rated', [
                'top_rated_product_list_priority' => [
                    'sort_by' => 'first_created',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                    'minimum_rating_point' => 'default',
                ],
            ], [
                'storefront' => ['item10', 'item2lower', 'item2upper', 'banana', 'item1'],
                'shop_grid' => ['item10', 'item2lower', 'item2upper', 'banana', 'item1'],
                'section' => ['item10', 'item2lower', 'item2upper', 'banana', 'item1'],
            ]],
            'top_rated / sort by most_order' => ['top_rated', [
                'top_rated_product_list_priority' => [
                    'sort_by' => 'most_order',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                    'minimum_rating_point' => 'default',
                ],
            ], [
                'storefront' => [
                    'item2lower',
                    'item10',
                    ['banana', 'item1'],
                    'item2upper',
                ],
                'shop_grid' => [
                    'item2lower',
                    'item10',
                    ['banana', 'item1'],
                    'item2upper',
                ],
                'section' => [
                    'item2lower',
                    'item10',
                    ['banana', 'item1'],
                    'item2upper',
                ],
            ]],
            'top_rated / sort by reviews_count' => ['top_rated', [
                'top_rated_product_list_priority' => [
                    'sort_by' => 'reviews_count',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                    'minimum_rating_point' => 'default',
                ],
            ], [
                'storefront' => [
                    ['item10', 'item1'],
                    ['item2lower', 'item2upper', 'banana'],
                ],
                'shop_grid' => [
                    ['item10', 'item1'],
                    ['item2lower', 'item2upper', 'banana'],
                ],
                'section' => [
                    ['item10', 'item1'],
                    ['item2lower', 'item2upper', 'banana'],
                ],
            ]],
            'top_rated / sort by rating' => ['top_rated', [
                'top_rated_product_list_priority' => [
                    'sort_by' => 'rating',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                    'minimum_rating_point' => 'default',
                ],
            ], [
                'storefront' => [
                    'item2upper',
                    ['item10', 'item2lower'],
                    'item1',
                    'banana',
                ],
                'shop_grid' => [
                    'item2upper',
                    ['item10', 'item2lower'],
                    'item1',
                    'banana',
                ],
                'section' => [
                    'item2upper',
                    ['item10', 'item2lower'],
                    'item1',
                    'banana',
                ],
            ]],
            'top_rated / sort by a_to_z' => ['top_rated', [
                'top_rated_product_list_priority' => [
                    'sort_by' => 'a_to_z',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                    'minimum_rating_point' => 'default',
                ],
            ], [
                'storefront' => [
                    'banana',
                    'item1',
                    'item10',
                    ['item2lower', 'item2upper'],
                ],
                'shop_grid' => [
                    'banana',
                    'item1',
                    'item10',
                    ['item2lower', 'item2upper'],
                ],
                'section' => [
                    'banana',
                    'item1',
                    'item10',
                    ['item2lower', 'item2upper'],
                ],
            ]],
            'top_rated / sort by z_to_a' => ['top_rated', [
                'top_rated_product_list_priority' => [
                    'sort_by' => 'z_to_a',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                    'minimum_rating_point' => 'default',
                ],
            ], [
                'storefront' => [
                    ['item2lower', 'item2upper'],
                    'item10',
                    'item1',
                    'banana',
                ],
                'shop_grid' => [
                    ['item2lower', 'item2upper'],
                    'item10',
                    'item1',
                    'banana',
                ],
                'section' => [
                    ['item2lower', 'item2upper'],
                    'item10',
                    'item1',
                    'banana',
                ],
            ]],
            'top_rated / out of stock desc' => ['top_rated', [
                'top_rated_product_list_priority' => [
                    'out_of_stock_product' => 'desc',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'temporary_close_sorting' => 'default',
                    'minimum_rating_point' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'item2upper', 'item10', 'item1', 'item2lower'],
                'shop_grid' => ['banana', 'item2upper', 'item10', 'item1', 'item2lower'],
                'section' => ['banana', 'item2upper', 'item10', 'item1', 'item2lower'],
            ]],
            'top_rated / out of stock hide' => ['top_rated', [
                'top_rated_product_list_priority' => [
                    'out_of_stock_product' => 'hide',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'temporary_close_sorting' => 'default',
                    'minimum_rating_point' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'item2upper', 'item10'],
                'shop_grid' => ['banana', 'item2upper', 'item10'],
                'section' => ['banana', 'item2upper', 'item10'],
            ]],
            'top_rated / temporary close desc' => ['top_rated', [
                'top_rated_product_list_priority' => [
                    'temporary_close_sorting' => 'desc',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                    'minimum_rating_point' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'item2lower', 'item10', 'item1', 'item2upper'],
                'shop_grid' => ['banana', 'item2lower', 'item10', 'item1', 'item2upper'],
                'section' => ['banana', 'item2lower', 'item10', 'item1', 'item2upper'],
            ]],
            'top_rated / temporary close hide' => ['top_rated', [
                'top_rated_product_list_priority' => [
                    'temporary_close_sorting' => 'hide',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                    'minimum_rating_point' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'item2lower', 'item10'],
                'shop_grid' => ['banana', 'item2lower', 'item10'],
                'section' => ['banana', 'item2lower', 'item10'],
            ]],
            'top_rated / minimum rating 4' => ['top_rated', [
                'top_rated_product_list_priority' => [
                    'minimum_rating_point' => '4',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item2upper', 'item2lower', 'item10'],
                'shop_grid' => ['item2upper', 'item2lower', 'item10'],
                'section' => ['item2upper', 'item2lower', 'item10'],
            ]],
            'top_rated / minimum rating 3.5' => ['top_rated', [
                'top_rated_product_list_priority' => [
                    'minimum_rating_point' => '3.5',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item1', 'item2upper', 'item2lower', 'item10'],
                'shop_grid' => ['item1', 'item2upper', 'item2lower', 'item10'],
                'section' => ['item1', 'item2upper', 'item2lower', 'item10'],
            ]],
            'top_rated / minimum rating 3' => ['top_rated', [
                'top_rated_product_list_priority' => [
                    'minimum_rating_point' => '3',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item1', 'item2upper', 'item2lower', 'item10'],
                'shop_grid' => ['item1', 'item2upper', 'item2lower', 'item10'],
                'section' => ['item1', 'item2upper', 'item2lower', 'item10'],
            ]],
            'top_rated / minimum rating 2' => ['top_rated', [
                'top_rated_product_list_priority' => [
                    'minimum_rating_point' => '2',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item1', 'banana', 'item2upper', 'item2lower', 'item10'],
                'shop_grid' => ['item1', 'banana', 'item2upper', 'item2lower', 'item10'],
                'section' => ['item1', 'banana', 'item2upper', 'item2lower', 'item10'],
            ]],
            'best_selling / custom sorting off' => ['best_selling', [
                'best_selling_product_list_priority' => [
                    'custom_sorting_status' => 0,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    'item2lower',
                    ['item10', 'apple'],
                    ['banana', 'item1'],
                ],
                'shop_grid' => [
                    'item2lower',
                    ['item10', 'apple'],
                    ['banana', 'item1'],
                ],
                'section' => [
                    'item2lower',
                    ['item10', 'apple'],
                    ['banana', 'item1'],
                ],
            ]],
            'best_selling / sort by latest_created' => ['best_selling', [
                'best_selling_product_list_priority' => [
                    'sort_by' => 'latest_created',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item1', 'banana', 'apple', 'item2lower', 'item10'],
                'shop_grid' => ['item1', 'banana', 'apple', 'item2lower', 'item10'],
                'section' => ['item1', 'banana', 'apple', 'item2lower', 'item10'],
            ]],
            'best_selling / sort by first_created' => ['best_selling', [
                'best_selling_product_list_priority' => [
                    'sort_by' => 'first_created',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item10', 'item2lower', 'apple', 'banana', 'item1'],
                'shop_grid' => ['item10', 'item2lower', 'apple', 'banana', 'item1'],
                'section' => ['item10', 'item2lower', 'apple', 'banana', 'item1'],
            ]],
            'best_selling / sort by most_order' => ['best_selling', [
                'best_selling_product_list_priority' => [
                    'sort_by' => 'most_order',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    'item2lower',
                    ['item10', 'apple'],
                    ['banana', 'item1'],
                ],
                'shop_grid' => [
                    'item2lower',
                    ['item10', 'apple'],
                    ['banana', 'item1'],
                ],
                'section' => [
                    'item2lower',
                    ['item10', 'apple'],
                    ['banana', 'item1'],
                ],
            ]],
            'best_selling / sort by reviews_count' => ['best_selling', [
                'best_selling_product_list_priority' => [
                    'sort_by' => 'reviews_count',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    ['item10', 'item1'],
                    ['item2lower', 'banana'],
                    'apple',
                ],
                'shop_grid' => [
                    ['item10', 'item1'],
                    ['item2lower', 'banana'],
                    'apple',
                ],
                'section' => [
                    ['item10', 'item1'],
                    ['item2lower', 'banana'],
                    'apple',
                ],
            ]],
            'best_selling / sort by rating' => ['best_selling', [
                'best_selling_product_list_priority' => [
                    'sort_by' => 'rating',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    ['item10', 'item2lower'],
                    'item1',
                    'banana',
                    'apple',
                ],
                'shop_grid' => [
                    ['item10', 'item2lower'],
                    'item1',
                    'banana',
                    'apple',
                ],
                'section' => [
                    ['item10', 'item2lower'],
                    'item1',
                    'banana',
                    'apple',
                ],
            ]],
            'best_selling / sort by a_to_z' => ['best_selling', [
                'best_selling_product_list_priority' => [
                    'sort_by' => 'a_to_z',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['apple', 'banana', 'item1', 'item10', 'item2lower'],
                'shop_grid' => ['apple', 'banana', 'item1', 'item10', 'item2lower'],
                'section' => ['apple', 'banana', 'item1', 'item10', 'item2lower'],
            ]],
            'best_selling / sort by z_to_a' => ['best_selling', [
                'best_selling_product_list_priority' => [
                    'sort_by' => 'z_to_a',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item2lower', 'item10', 'item1', 'banana', 'apple'],
                'shop_grid' => ['item2lower', 'item10', 'item1', 'banana', 'apple'],
                'section' => ['item2lower', 'item10', 'item1', 'banana', 'apple'],
            ]],
            'best_selling / out of stock desc' => ['best_selling', [
                'best_selling_product_list_priority' => [
                    'out_of_stock_product' => 'desc',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item10', 'item1', 'item2lower'],
                'shop_grid' => ['banana', 'apple', 'item10', 'item1', 'item2lower'],
                'section' => ['banana', 'apple', 'item10', 'item1', 'item2lower'],
            ]],
            'best_selling / out of stock hide' => ['best_selling', [
                'best_selling_product_list_priority' => [
                    'out_of_stock_product' => 'hide',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item10'],
                'shop_grid' => ['banana', 'apple', 'item10'],
                'section' => ['banana', 'apple', 'item10'],
            ]],
            'best_selling / temporary close desc' => ['best_selling', [
                'best_selling_product_list_priority' => [
                    'temporary_close_sorting' => 'desc',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item2lower', 'item10', 'item1'],
                'shop_grid' => ['banana', 'apple', 'item2lower', 'item10', 'item1'],
                'section' => ['banana', 'apple', 'item2lower', 'item10', 'item1'],
            ]],
            'best_selling / temporary close hide' => ['best_selling', [
                'best_selling_product_list_priority' => [
                    'temporary_close_sorting' => 'hide',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item2lower', 'item10'],
                'shop_grid' => ['banana', 'apple', 'item2lower', 'item10'],
                'section' => ['banana', 'apple', 'item2lower', 'item10'],
            ]],
            'featured_deal / custom sorting off' => ['featured_deal', [
                'feature_deal_priority' => [
                    'custom_sorting_status' => 0,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
                'shop_grid' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
                'home_rail' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
            ]],
            'featured_deal / sort by latest_created' => ['featured_deal', [
                'feature_deal_priority' => [
                    'sort_by' => 'latest_created',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
                'shop_grid' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
                'home_rail' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
            ]],
            'featured_deal / sort by first_created' => ['featured_deal', [
                'feature_deal_priority' => [
                    'sort_by' => 'first_created',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item10', 'item2lower', 'item2upper', 'apple', 'banana', 'item1'],
                'shop_grid' => ['item10', 'item2lower', 'item2upper', 'apple', 'banana', 'item1'],
                'home_rail' => ['item10', 'item2lower', 'item2upper', 'apple', 'banana', 'item1'],
            ]],
            'featured_deal / sort by most_order' => ['featured_deal', [
                'feature_deal_priority' => [
                    'sort_by' => 'most_order',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    'item2lower',
                    ['apple', 'item10'],
                    ['item1', 'banana'],
                    'item2upper',
                ],
                'shop_grid' => [
                    'item2lower',
                    ['apple', 'item10'],
                    ['item1', 'banana'],
                    'item2upper',
                ],
                'home_rail' => [
                    'item2lower',
                    ['item10', 'apple'],
                    ['banana', 'item1'],
                    'item2upper',
                ],
            ]],
            'featured_deal / sort by reviews_count' => ['featured_deal', [
                'feature_deal_priority' => [
                    'sort_by' => 'reviews_count',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    ['item1', 'item10'],
                    ['banana', 'item2upper', 'item2lower'],
                    'apple',
                ],
                'shop_grid' => [
                    ['item1', 'item10'],
                    ['banana', 'item2upper', 'item2lower'],
                    'apple',
                ],
                'home_rail' => [
                    ['item10', 'item1'],
                    ['item2lower', 'item2upper', 'banana'],
                    'apple',
                ],
            ]],
            'featured_deal / sort by rating' => ['featured_deal', [
                'feature_deal_priority' => [
                    'sort_by' => 'rating',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    'item2upper',
                    ['item10', 'item2lower'],
                    'item1',
                    'banana',
                    'apple',
                ],
                'shop_grid' => [
                    'item2upper',
                    ['item2lower', 'item10'],
                    'item1',
                    'banana',
                    'apple',
                ],
                'home_rail' => [
                    'item2upper',
                    ['item10', 'item2lower'],
                    'item1',
                    'banana',
                    'apple',
                ],
            ]],
            'featured_deal / sort by a_to_z' => ['featured_deal', [
                'feature_deal_priority' => [
                    'sort_by' => 'a_to_z',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['apple', 'banana', 'item1', 'item10', 'item2upper', 'item2lower'],
                'shop_grid' => ['apple', 'banana', 'item1', 'item10', 'item2upper', 'item2lower'],
                'home_rail' => [
                    'apple',
                    'banana',
                    'item1',
                    ['item2lower', 'item2upper'],
                    'item10',
                ],
            ]],
            'featured_deal / sort by z_to_a' => ['featured_deal', [
                'feature_deal_priority' => [
                    'sort_by' => 'z_to_a',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item2upper', 'item2lower', 'item10', 'item1', 'banana', 'apple'],
                'shop_grid' => ['item2upper', 'item2lower', 'item10', 'item1', 'banana', 'apple'],
                'home_rail' => [
                    'item10',
                    ['item2lower', 'item2upper'],
                    'item1',
                    'banana',
                    'apple',
                ],
            ]],
            'featured_deal / out of stock desc' => ['featured_deal', [
                'feature_deal_priority' => [
                    'out_of_stock_product' => 'desc',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item2upper', 'item10', 'item1', 'item2lower'],
                'shop_grid' => ['banana', 'apple', 'item2upper', 'item10', 'item1', 'item2lower'],
                'home_rail' => ['banana', 'apple', 'item2upper', 'item10', 'item1', 'item2lower'],
            ]],
            'featured_deal / out of stock hide' => ['featured_deal', [
                'feature_deal_priority' => [
                    'out_of_stock_product' => 'hide',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item2upper', 'item10'],
                'shop_grid' => ['banana', 'apple', 'item2upper', 'item10'],
                'home_rail' => ['banana', 'apple', 'item2upper', 'item10'],
            ]],
            'featured_deal / temporary close desc' => ['featured_deal', [
                'feature_deal_priority' => [
                    'temporary_close_sorting' => 'desc',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item2lower', 'item10', 'item1', 'item2upper'],
                'shop_grid' => ['banana', 'apple', 'item2lower', 'item10', 'item1', 'item2upper'],
                'home_rail' => ['banana', 'apple', 'item2lower', 'item10', 'item1', 'item2upper'],
            ]],
            'featured_deal / temporary close hide' => ['featured_deal', [
                'feature_deal_priority' => [
                    'temporary_close_sorting' => 'hide',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item2lower', 'item10'],
                'shop_grid' => ['banana', 'apple', 'item2lower', 'item10'],
                'home_rail' => ['banana', 'apple', 'item2lower', 'item10'],
            ]],
            'flash_deal / custom sorting off' => ['flash_deal', [
                'flash_deal_priority' => [
                    'custom_sorting_status' => 0,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
            ]],
            'flash_deal / sort by latest_created' => ['flash_deal', [
                'flash_deal_priority' => [
                    'sort_by' => 'latest_created',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
            ]],
            'flash_deal / sort by first_created' => ['flash_deal', [
                'flash_deal_priority' => [
                    'sort_by' => 'first_created',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item10', 'item2lower', 'item2upper', 'apple', 'banana', 'item1'],
            ]],
            'flash_deal / sort by most_order' => ['flash_deal', [
                'flash_deal_priority' => [
                    'sort_by' => 'most_order',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    'item2lower',
                    ['apple', 'item10'],
                    ['item1', 'banana'],
                    'item2upper',
                ],
            ]],
            'flash_deal / sort by reviews_count' => ['flash_deal', [
                'flash_deal_priority' => [
                    'sort_by' => 'reviews_count',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    ['item1', 'item10'],
                    ['banana', 'item2upper', 'item2lower'],
                    'apple',
                ],
            ]],
            'flash_deal / sort by rating' => ['flash_deal', [
                'flash_deal_priority' => [
                    'sort_by' => 'rating',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    'item2upper',
                    ['item10', 'item2lower'],
                    'item1',
                    'banana',
                    'apple',
                ],
            ]],
            'flash_deal / sort by a_to_z' => ['flash_deal', [
                'flash_deal_priority' => [
                    'sort_by' => 'a_to_z',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['apple', 'banana', 'item1', 'item10', 'item2upper', 'item2lower'],
            ]],
            'flash_deal / sort by z_to_a' => ['flash_deal', [
                'flash_deal_priority' => [
                    'sort_by' => 'z_to_a',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item2upper', 'item2lower', 'item10', 'item1', 'banana', 'apple'],
            ]],
            'flash_deal / out of stock desc' => ['flash_deal', [
                'flash_deal_priority' => [
                    'out_of_stock_product' => 'desc',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item2upper', 'item10', 'item1', 'item2lower'],
            ]],
            'flash_deal / out of stock hide' => ['flash_deal', [
                'flash_deal_priority' => [
                    'out_of_stock_product' => 'hide',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item2upper', 'item10'],
            ]],
            'flash_deal / temporary close desc' => ['flash_deal', [
                'flash_deal_priority' => [
                    'temporary_close_sorting' => 'desc',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item2lower', 'item10', 'item1', 'item2upper'],
            ]],
            'flash_deal / temporary close hide' => ['flash_deal', [
                'flash_deal_priority' => [
                    'temporary_close_sorting' => 'hide',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item2lower', 'item10'],
            ]],
            'clearance / custom sorting off' => ['clearance', [
                'stock_clearance_product_list_priority' => [
                    'custom_sorting_status' => 0,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
                'shop_grid' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
                'home_rail' => [
                    ['item10', 'item2lower', 'item2upper', 'apple', 'banana', 'item1'],
                ],
            ]],
            'clearance / sort by latest_created' => ['clearance', [
                'stock_clearance_product_list_priority' => [
                    'sort_by' => 'latest_created',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
                'shop_grid' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
                'home_rail' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
            ]],
            'clearance / sort by first_created' => ['clearance', [
                'stock_clearance_product_list_priority' => [
                    'sort_by' => 'first_created',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item10', 'item2lower', 'item2upper', 'apple', 'banana', 'item1'],
                'shop_grid' => ['item10', 'item2lower', 'item2upper', 'apple', 'banana', 'item1'],
                'home_rail' => ['item10', 'item2lower', 'item2upper', 'apple', 'banana', 'item1'],
            ]],
            'clearance / sort by most_order' => ['clearance', [
                'stock_clearance_product_list_priority' => [
                    'sort_by' => 'most_order',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    'item2lower',
                    ['apple', 'item10'],
                    ['item1', 'banana'],
                    'item2upper',
                ],
                'shop_grid' => [
                    'item2lower',
                    ['apple', 'item10'],
                    ['item1', 'banana'],
                    'item2upper',
                ],
                'home_rail' => [
                    'item2lower',
                    ['item10', 'apple'],
                    ['banana', 'item1'],
                    'item2upper',
                ],
            ]],
            'clearance / sort by reviews_count' => ['clearance', [
                'stock_clearance_product_list_priority' => [
                    'sort_by' => 'reviews_count',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    ['item1', 'item10'],
                    ['banana', 'item2upper', 'item2lower'],
                    'apple',
                ],
                'shop_grid' => [
                    ['item1', 'item10'],
                    ['banana', 'item2upper', 'item2lower'],
                    'apple',
                ],
                'home_rail' => [
                    ['item10', 'item1'],
                    ['item2lower', 'item2upper', 'banana'],
                    'apple',
                ],
            ]],
            'clearance / sort by rating' => ['clearance', [
                'stock_clearance_product_list_priority' => [
                    'sort_by' => 'rating',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    'item2upper',
                    ['item10', 'item2lower'],
                    'item1',
                    'banana',
                    'apple',
                ],
                'shop_grid' => [
                    'item2upper',
                    ['item2lower', 'item10'],
                    'item1',
                    'banana',
                    'apple',
                ],
                'home_rail' => [
                    'item2upper',
                    ['item10', 'item2lower'],
                    'item1',
                    'banana',
                    'apple',
                ],
            ]],
            'clearance / sort by a_to_z' => ['clearance', [
                'stock_clearance_product_list_priority' => [
                    'sort_by' => 'a_to_z',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['apple', 'banana', 'item1', 'item10', 'item2upper', 'item2lower'],
                'shop_grid' => ['apple', 'banana', 'item1', 'item10', 'item2upper', 'item2lower'],
                'home_rail' => ['apple', 'banana', 'item1', 'item10', 'item2upper', 'item2lower'],
            ]],
            'clearance / sort by z_to_a' => ['clearance', [
                'stock_clearance_product_list_priority' => [
                    'sort_by' => 'z_to_a',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item2upper', 'item2lower', 'item10', 'item1', 'banana', 'apple'],
                'shop_grid' => ['item2upper', 'item2lower', 'item10', 'item1', 'banana', 'apple'],
                'home_rail' => ['item2upper', 'item2lower', 'item10', 'item1', 'banana', 'apple'],
            ]],
            'clearance / sort by clearance_expiration_date' => ['clearance', [
                'stock_clearance_product_list_priority' => [
                    'sort_by' => 'clearance_expiration_date',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    ['item1', 'item2upper'],
                    ['banana', 'apple', 'item2lower', 'item10'],
                ],
                'shop_grid' => [
                    ['item1', 'item2upper'],
                    ['banana', 'apple', 'item2lower', 'item10'],
                ],
                'home_rail' => [
                    ['item2upper', 'item1'],
                    ['item10', 'item2lower', 'apple', 'banana'],
                ],
            ]],
            'clearance / out of stock desc' => ['clearance', [
                'stock_clearance_product_list_priority' => [
                    'out_of_stock_product' => 'desc',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item2upper', 'item10', 'item1', 'item2lower'],
                'shop_grid' => ['banana', 'apple', 'item2upper', 'item10', 'item1', 'item2lower'],
                'home_rail' => ['banana', 'apple', 'item2upper', 'item10', 'item1', 'item2lower'],
            ]],
            'clearance / out of stock hide' => ['clearance', [
                'stock_clearance_product_list_priority' => [
                    'out_of_stock_product' => 'hide',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item2upper', 'item10'],
                'shop_grid' => ['banana', 'apple', 'item2upper', 'item10'],
                'home_rail' => ['banana', 'apple', 'item2upper', 'item10'],
            ]],
            'clearance / temporary close desc' => ['clearance', [
                'stock_clearance_product_list_priority' => [
                    'temporary_close_sorting' => 'desc',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item2lower', 'item10', 'item1', 'item2upper'],
                'shop_grid' => ['banana', 'apple', 'item2lower', 'item10', 'item1', 'item2upper'],
                'home_rail' => ['banana', 'apple', 'item2lower', 'item10', 'item1', 'item2upper'],
            ]],
            'clearance / temporary close hide' => ['clearance', [
                'stock_clearance_product_list_priority' => [
                    'temporary_close_sorting' => 'hide',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item2lower', 'item10'],
                'shop_grid' => ['banana', 'apple', 'item2lower', 'item10'],
                'home_rail' => ['banana', 'apple', 'item2lower', 'item10'],
            ]],
            'vendor_list / custom sorting off' => ['vendor_list', [
                'vendor_product_list_priority' => [
                    'custom_sorting_status' => 0,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item2lower', 'item10'],
                'shop_grid' => ['banana', 'apple', 'item2lower', 'item10'],
            ]],
            'vendor_list / sort by latest_created' => ['vendor_list', [
                'vendor_product_list_priority' => [
                    'sort_by' => 'latest_created',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item2lower', 'item10'],
                'shop_grid' => ['banana', 'apple', 'item2lower', 'item10'],
            ]],
            'vendor_list / sort by first_created' => ['vendor_list', [
                'vendor_product_list_priority' => [
                    'sort_by' => 'first_created',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item10', 'item2lower', 'apple', 'banana'],
                'shop_grid' => ['item10', 'item2lower', 'apple', 'banana'],
            ]],
            'vendor_list / sort by most_order' => ['vendor_list', [
                'vendor_product_list_priority' => [
                    'sort_by' => 'most_order',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    'item2lower',
                    ['apple', 'item10'],
                    'banana',
                ],
                'shop_grid' => [
                    'item2lower',
                    ['apple', 'item10'],
                    'banana',
                ],
            ]],
            'vendor_list / sort by reviews_count' => ['vendor_list', [
                'vendor_product_list_priority' => [
                    'sort_by' => 'reviews_count',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    'item10',
                    ['banana', 'item2lower'],
                    'apple',
                ],
                'shop_grid' => [
                    'item10',
                    ['banana', 'item2lower'],
                    'apple',
                ],
            ]],
            'vendor_list / sort by rating' => ['vendor_list', [
                'vendor_product_list_priority' => [
                    'sort_by' => 'rating',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    ['item10', 'item2lower'],
                    'banana',
                    'apple',
                ],
                'shop_grid' => [
                    ['item2lower', 'item10'],
                    'banana',
                    'apple',
                ],
            ]],
            'vendor_list / sort by a_to_z' => ['vendor_list', [
                'vendor_product_list_priority' => [
                    'sort_by' => 'a_to_z',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['apple', 'banana', 'item10', 'item2lower'],
                'shop_grid' => ['apple', 'banana', 'item10', 'item2lower'],
            ]],
            'vendor_list / sort by z_to_a' => ['vendor_list', [
                'vendor_product_list_priority' => [
                    'sort_by' => 'z_to_a',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item2lower', 'item10', 'banana', 'apple'],
                'shop_grid' => ['item2lower', 'item10', 'banana', 'apple'],
            ]],
            'vendor_list / out of stock desc' => ['vendor_list', [
                'vendor_product_list_priority' => [
                    'out_of_stock_product' => 'desc',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item10', 'item2lower'],
                'shop_grid' => ['banana', 'apple', 'item10', 'item2lower'],
            ]],
            'vendor_list / out of stock hide' => ['vendor_list', [
                'vendor_product_list_priority' => [
                    'out_of_stock_product' => 'hide',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item10'],
                'shop_grid' => ['banana', 'apple', 'item10'],
            ]],
            'search / custom sorting off' => ['search', [
                'searched_product_list_priority' => [
                    'custom_sorting_status' => 0,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    'item1',
                    'item10',
                    ['item2lower', 'item2upper'],
                ],
                'shop_grid' => [
                    'item1',
                    'item10',
                    ['item2lower', 'item2upper'],
                ],
                'section' => [
                    'item1',
                    'item10',
                    ['item2lower', 'item2upper'],
                ],
            ]],
            'search / out of stock desc' => ['search', [
                'searched_product_list_priority' => [
                    'out_of_stock_product' => 'desc',
                    'custom_sorting_status' => 1,
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item10', 'item2upper', 'item1', 'item2lower'],
                'shop_grid' => ['item10', 'item2upper', 'item1', 'item2lower'],
                'section' => ['item10', 'item2upper', 'item1', 'item2lower'],
            ]],
            'search / out of stock hide' => ['search', [
                'searched_product_list_priority' => [
                    'out_of_stock_product' => 'hide',
                    'custom_sorting_status' => 1,
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item10', 'item2upper'],
                'shop_grid' => ['item10', 'item2upper'],
                'section' => ['item10', 'item2upper'],
            ]],
            'search / temporary close desc' => ['search', [
                'searched_product_list_priority' => [
                    'temporary_close_sorting' => 'desc',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                ],
            ], [
                'storefront' => ['item10', 'item2lower', 'item1', 'item2upper'],
                'shop_grid' => ['item10', 'item2lower', 'item1', 'item2upper'],
                'section' => ['item10', 'item2lower', 'item1', 'item2upper'],
            ]],
            'search / temporary close hide' => ['search', [
                'searched_product_list_priority' => [
                    'temporary_close_sorting' => 'hide',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                ],
            ], [
                'storefront' => ['item10', 'item2lower'],
                'shop_grid' => ['item10', 'item2lower'],
                'section' => ['item10', 'item2lower'],
            ]],
            'category / custom sorting off' => ['category', [
                'category_wise_product_list_priority' => [
                    'custom_sorting_status' => 0,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    'item2lower',
                    ['item10', 'apple'],
                    ['banana', 'item1'],
                    'item2upper',
                ],
                'shop_grid' => [
                    'item2lower',
                    ['item10', 'apple'],
                    ['banana', 'item1'],
                    'item2upper',
                ],
            ]],
            'category / sort by latest_created' => ['category', [
                'category_wise_product_list_priority' => [
                    'sort_by' => 'latest_created',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
                'shop_grid' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
            ]],
            'category / sort by first_created' => ['category', [
                'category_wise_product_list_priority' => [
                    'sort_by' => 'first_created',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['item10', 'item2lower', 'item2upper', 'apple', 'banana', 'item1'],
                'shop_grid' => ['item10', 'item2lower', 'item2upper', 'apple', 'banana', 'item1'],
            ]],
            'category / sort by most_order' => ['category', [
                'category_wise_product_list_priority' => [
                    'sort_by' => 'most_order',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    'item2lower',
                    ['item10', 'apple'],
                    ['banana', 'item1'],
                    'item2upper',
                ],
                'shop_grid' => [
                    'item2lower',
                    ['item10', 'apple'],
                    ['banana', 'item1'],
                    'item2upper',
                ],
            ]],
            'category / sort by reviews_count' => ['category', [
                'category_wise_product_list_priority' => [
                    'sort_by' => 'reviews_count',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    ['item10', 'item1'],
                    ['item2lower', 'item2upper', 'banana'],
                    'apple',
                ],
                'shop_grid' => [
                    ['item10', 'item1'],
                    ['item2lower', 'item2upper', 'banana'],
                    'apple',
                ],
            ]],
            'category / sort by rating' => ['category', [
                'category_wise_product_list_priority' => [
                    'sort_by' => 'rating',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    'item2upper',
                    ['item10', 'item2lower'],
                    'item1',
                    'banana',
                    'apple',
                ],
                'shop_grid' => [
                    'item2upper',
                    ['item10', 'item2lower'],
                    'item1',
                    'banana',
                    'apple',
                ],
            ]],
            'category / sort by a_to_z' => ['category', [
                'category_wise_product_list_priority' => [
                    'sort_by' => 'a_to_z',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    'apple',
                    'banana',
                    'item1',
                    'item10',
                    ['item2lower', 'item2upper'],
                ],
                'shop_grid' => [
                    'apple',
                    'banana',
                    'item1',
                    'item10',
                    ['item2lower', 'item2upper'],
                ],
            ]],
            'category / sort by z_to_a' => ['category', [
                'category_wise_product_list_priority' => [
                    'sort_by' => 'z_to_a',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => [
                    ['item2lower', 'item2upper'],
                    'item10',
                    'item1',
                    'banana',
                    'apple',
                ],
                'shop_grid' => [
                    ['item2lower', 'item2upper'],
                    'item10',
                    'item1',
                    'banana',
                    'apple',
                ],
            ]],
            'category / out of stock desc' => ['category', [
                'category_wise_product_list_priority' => [
                    'out_of_stock_product' => 'desc',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item2upper', 'item10', 'item1', 'item2lower'],
                'shop_grid' => ['banana', 'apple', 'item2upper', 'item10', 'item1', 'item2lower'],
            ]],
            'category / out of stock hide' => ['category', [
                'category_wise_product_list_priority' => [
                    'out_of_stock_product' => 'hide',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['apple', 'item2upper', 'item10'],
                'shop_grid' => ['apple', 'item2upper', 'item10'],
            ]],
            'category / temporary close desc' => ['category', [
                'category_wise_product_list_priority' => [
                    'temporary_close_sorting' => 'desc',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item2lower', 'item10', 'item1', 'item2upper'],
                'shop_grid' => ['banana', 'apple', 'item2lower', 'item10', 'item1', 'item2upper'],
            ]],
            'category / temporary close hide' => ['category', [
                'category_wise_product_list_priority' => [
                    'temporary_close_sorting' => 'hide',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                ],
            ], [
                'storefront' => ['banana', 'apple', 'item2lower', 'item10'],
                'shop_grid' => ['banana', 'apple', 'item2lower', 'item10'],
            ]],
            'new_arrival / custom sorting off' => ['new_arrival', [
                'new_arrival_product_list_priority' => [
                    'custom_sorting_status' => 0,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                    'duration' => 1,
                    'duration_type' => 'month',
                ],
            ], [
                'section' => [
                    'item2lower',
                    ['item10', 'apple'],
                    ['banana', 'item1'],
                    'item2upper',
                ],
                'home_rail' => [
                    'item2lower',
                    ['item10', 'apple'],
                    ['banana', 'item1'],
                    'item2upper',
                ],
            ]],
            'new_arrival / sort by latest_created' => ['new_arrival', [
                'new_arrival_product_list_priority' => [
                    'sort_by' => 'latest_created',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                    'duration' => 1,
                    'duration_type' => 'month',
                ],
            ], [
                'section' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
                'home_rail' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
            ]],
            'new_arrival / sort by first_created' => ['new_arrival', [
                'new_arrival_product_list_priority' => [
                    'sort_by' => 'first_created',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                    'duration' => 1,
                    'duration_type' => 'month',
                ],
            ], [
                'section' => ['item10', 'item2lower', 'item2upper', 'apple', 'banana', 'item1'],
                'home_rail' => ['item10', 'item2lower', 'item2upper', 'apple', 'banana', 'item1'],
            ]],
            'new_arrival / sort by most_order' => ['new_arrival', [
                'new_arrival_product_list_priority' => [
                    'sort_by' => 'most_order',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                    'duration' => 1,
                    'duration_type' => 'month',
                ],
            ], [
                'section' => [
                    'item2lower',
                    ['item10', 'apple'],
                    ['banana', 'item1'],
                    'item2upper',
                ],
                'home_rail' => [
                    'item2lower',
                    ['item10', 'apple'],
                    ['banana', 'item1'],
                    'item2upper',
                ],
            ]],
            'new_arrival / sort by reviews_count' => ['new_arrival', [
                'new_arrival_product_list_priority' => [
                    'sort_by' => 'reviews_count',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                    'duration' => 1,
                    'duration_type' => 'month',
                ],
            ], [
                'section' => [
                    ['item10', 'item1'],
                    ['item2lower', 'item2upper', 'banana'],
                    'apple',
                ],
                'home_rail' => [
                    ['item10', 'item1'],
                    ['item2lower', 'item2upper', 'banana'],
                    'apple',
                ],
            ]],
            'new_arrival / sort by rating' => ['new_arrival', [
                'new_arrival_product_list_priority' => [
                    'sort_by' => 'rating',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                    'duration' => 1,
                    'duration_type' => 'month',
                ],
            ], [
                'section' => [
                    'item2upper',
                    ['item10', 'item2lower'],
                    'item1',
                    'banana',
                    'apple',
                ],
                'home_rail' => [
                    'item2upper',
                    ['item10', 'item2lower'],
                    'item1',
                    'banana',
                    'apple',
                ],
            ]],
            'new_arrival / sort by a_to_z' => ['new_arrival', [
                'new_arrival_product_list_priority' => [
                    'sort_by' => 'a_to_z',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                    'duration' => 1,
                    'duration_type' => 'month',
                ],
            ], [
                'section' => [
                    'apple',
                    'banana',
                    'item1',
                    'item10',
                    ['item2lower', 'item2upper'],
                ],
                'home_rail' => [
                    'apple',
                    'banana',
                    'item1',
                    'item10',
                    ['item2lower', 'item2upper'],
                ],
            ]],
            'new_arrival / sort by z_to_a' => ['new_arrival', [
                'new_arrival_product_list_priority' => [
                    'sort_by' => 'z_to_a',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                    'duration' => 1,
                    'duration_type' => 'month',
                ],
            ], [
                'section' => [
                    ['item2lower', 'item2upper'],
                    'item10',
                    'item1',
                    'banana',
                    'apple',
                ],
                'home_rail' => [
                    ['item2lower', 'item2upper'],
                    'item10',
                    'item1',
                    'banana',
                    'apple',
                ],
            ]],
            'new_arrival / out of stock desc' => ['new_arrival', [
                'new_arrival_product_list_priority' => [
                    'out_of_stock_product' => 'desc',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'temporary_close_sorting' => 'default',
                    'duration' => 1,
                    'duration_type' => 'month',
                ],
            ], [
                'section' => ['banana', 'apple', 'item2upper', 'item10', 'item1', 'item2lower'],
                'home_rail' => ['banana', 'apple', 'item2upper', 'item10', 'item1', 'item2lower'],
            ]],
            'new_arrival / out of stock hide' => ['new_arrival', [
                'new_arrival_product_list_priority' => [
                    'out_of_stock_product' => 'hide',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'temporary_close_sorting' => 'default',
                    'duration' => 1,
                    'duration_type' => 'month',
                ],
            ], [
                'section' => ['banana', 'apple', 'item2upper', 'item10'],
                'home_rail' => ['banana', 'apple', 'item2upper', 'item10'],
            ]],
            'new_arrival / temporary close desc' => ['new_arrival', [
                'new_arrival_product_list_priority' => [
                    'temporary_close_sorting' => 'desc',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                    'duration' => 1,
                    'duration_type' => 'month',
                ],
            ], [
                'section' => ['banana', 'apple', 'item2lower', 'item10', 'item1', 'item2upper'],
                'home_rail' => ['banana', 'apple', 'item2lower', 'item10', 'item1', 'item2upper'],
            ]],
            'new_arrival / temporary close hide' => ['new_arrival', [
                'new_arrival_product_list_priority' => [
                    'temporary_close_sorting' => 'hide',
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                    'duration' => 1,
                    'duration_type' => 'month',
                ],
            ], [
                'section' => ['banana', 'apple', 'item2lower', 'item10'],
                'home_rail' => ['banana', 'apple', 'item2lower', 'item10'],
            ]],
            'clearance vendor priority / no vendor priority' => ['clearance', [
                'stock_clearance_product_list_priority' => [
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
                'stock_clearance_vendor_priority' => [],
            ], [
                'storefront' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
                'shop_grid' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
                'home_rail' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
            ]],
            'clearance vendor priority / closed shop first' => ['clearance', [
                'stock_clearance_product_list_priority' => [
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
                'stock_clearance_vendor_priority' => ['closed', 'open'],
            ], [
                'storefront' => ['item1', 'item2upper', 'banana', 'apple', 'item2lower', 'item10'],
                'shop_grid' => ['item1', 'item2upper', 'banana', 'apple', 'item2lower', 'item10'],
                'home_rail' => ['item1', 'item2upper', 'banana', 'apple', 'item2lower', 'item10'],
            ]],
            'clearance vendor priority / open shop first' => ['clearance', [
                'stock_clearance_product_list_priority' => [
                    'custom_sorting_status' => 1,
                    'sort_by' => 'latest_created',
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
                'stock_clearance_vendor_priority' => ['open', 'closed'],
            ], [
                'storefront' => ['banana', 'apple', 'item2lower', 'item10', 'item1', 'item2upper'],
                'shop_grid' => ['banana', 'apple', 'item2lower', 'item10', 'item1', 'item2upper'],
                'home_rail' => ['banana', 'apple', 'item2lower', 'item10', 'item1', 'item2upper'],
            ]],
        ];
    }

    public static function storefrontSorts(): array
    {
        return [
            'storefront sort latest' => ['sort:latest', [], [
                'storefront' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
                'shop_grid' => ['item1', 'banana', 'apple', 'item2upper', 'item2lower', 'item10'],
            ]],
            'storefront sort low-high' => ['sort:low-high', [], [
                'storefront' => [
                    'apple',
                    ['item2upper', 'item2lower'],
                    'banana',
                    ['item1', 'item10'],
                ],
                'shop_grid' => [
                    'apple',
                    ['item2upper', 'item2lower'],
                    'banana',
                    ['item1', 'item10'],
                ],
            ]],
            'storefront sort high-low' => ['sort:high-low', [], [
                'storefront' => [
                    ['item1', 'item10'],
                    'banana',
                    ['item2upper', 'item2lower'],
                    'apple',
                ],
                'shop_grid' => [
                    ['item1', 'item10'],
                    'banana',
                    ['item2upper', 'item2lower'],
                    'apple',
                ],
            ]],
            'storefront sort a-z' => ['sort:a-z', [], [
                'storefront' => ['apple', 'banana', 'item1', 'item10', 'item2upper', 'item2lower'],
                'shop_grid' => ['apple', 'banana', 'item1', 'item10', 'item2upper', 'item2lower'],
            ]],
            'storefront sort z-a' => ['sort:z-a', [], [
                'storefront' => ['item2upper', 'item2lower', 'item10', 'item1', 'banana', 'apple'],
                'shop_grid' => ['item2upper', 'item2lower', 'item10', 'item1', 'banana', 'apple'],
            ]],
            'storefront sort rating-low-high' => ['sort:rating-low-high', [], [
                'storefront' => ['apple', 'banana', 'item1', 'item2lower', 'item10', 'item2upper'],
                'shop_grid' => ['apple', 'banana', 'item1', 'item2lower', 'item10', 'item2upper'],
            ]],
            'storefront sort rating-high-low' => ['sort:rating-high-low', [], [
                'storefront' => ['item2upper', 'item10', 'item2lower', 'item1', 'banana', 'apple'],
                'shop_grid' => ['item2upper', 'item10', 'item2lower', 'item1', 'banana', 'apple'],
            ]],
            'latest keeps the top-rated rank' => ['ranked:top-rated', [], [
                'storefront' => ['item2upper', 'item10', 'item2lower', 'item1', 'banana'],
                'shop_grid' => ['item2upper', 'item10', 'item2lower', 'item1', 'banana'],
            ]],
            'latest keeps the best-selling rank' => ['ranked:best-selling', [], [
                'storefront' => [
                    'item2lower',
                    ['item10', 'apple'],
                    ['banana', 'item1'],
                ],
                'shop_grid' => [
                    'item2lower',
                    ['item10', 'apple'],
                    ['banana', 'item1'],
                ],
            ]],
            'latest keeps the most-favorite rank' => ['ranked:most-favorite', [], [
                'storefront' => ['item2upper', 'item10'],
                'shop_grid' => ['item2upper', 'item10'],
            ]],
            'clearance latest drops an inactive clearance' => ['clearance:latest', [], [
                'storefront' => ['item1', 'banana', 'item2upper', 'item2lower', 'item10'],
            ]],
            'clearance a-z keeps an inactive clearance' => ['clearance:a-z', [], [
                'storefront' => ['apple', 'banana', 'item1', 'item10', 'item2upper', 'item2lower'],
            ]],
            'rating band 4' => ['rating:4', [], [
                'storefront' => ['item2lower', 'item10'],
                'shop_grid' => ['item2lower', 'item10'],
            ]],
            'rating band 3,5' => ['rating:3,5', [], [
                'storefront' => ['item1', 'item2upper'],
                'shop_grid' => ['item1', 'item2upper'],
            ]],
            'rating band 2' => ['rating:2', [], [
                'storefront' => ['banana'],
                'shop_grid' => ['banana'],
            ]],
            'rating band 1' => ['rating:1', [], [
                'storefront' => [],
                'shop_grid' => [],
            ]],
        ];
    }

    public static function translatedSearch(): array
    {
        return [
            'translated / custom sorting off' => ['translated', [
                'searched_product_list_priority' => [
                    'custom_sorting_status' => 0,
                    'out_of_stock_product' => 'default',
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['apple', 'item10', 'item2upper'],
                'section' => ['item2upper', 'item10', 'apple'],
            ]],
            'translated / out of stock desc' => ['translated', [
                'searched_product_list_priority' => [
                    'out_of_stock_product' => 'desc',
                    'custom_sorting_status' => 1,
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['apple', 'item10', 'item2upper'],
                'section' => ['item2upper', 'item10', 'apple'],
            ]],
            'translated / out of stock hide' => ['translated', [
                'searched_product_list_priority' => [
                    'out_of_stock_product' => 'hide',
                    'custom_sorting_status' => 1,
                    'temporary_close_sorting' => 'default',
                ],
            ], [
                'storefront' => ['apple', 'item10', 'item2upper'],
                'section' => ['item2upper', 'item10', 'apple'],
            ]],
            'translated / temporary close desc' => ['translated', [
                'searched_product_list_priority' => [
                    'temporary_close_sorting' => 'desc',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                ],
            ], [
                'storefront' => ['apple', 'item10', 'item2upper'],
                'section' => ['item10', 'apple', 'item2upper'],
            ]],
            'translated / temporary close hide' => ['translated', [
                'searched_product_list_priority' => [
                    'temporary_close_sorting' => 'hide',
                    'custom_sorting_status' => 1,
                    'out_of_stock_product' => 'default',
                ],
            ], [
                'storefront' => ['apple', 'item10'],
                'section' => ['item10', 'apple'],
            ]],
        ];
    }
}
