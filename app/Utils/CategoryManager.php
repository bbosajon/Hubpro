<?php

namespace App\Utils;

use App\Models\Author;
use App\Models\Category;
use App\Models\DigitalProductAuthor;
use App\Models\DigitalProductPublishingHouse;
use App\Models\Product;
use App\Models\PublishingHouse;
use Illuminate\Database\Eloquent\Collection;

class CategoryManager
{
    public static function parents(): Collection|array
    {
        return Category::with(['childes.childes'])->where('position', 0)->orderBy('priority', 'desc')->get();
    }

    public static function child($parent_id)
    {
        return Category::where(['parent_id' => $parent_id])->get();
    }

    public static function products($category_id, $request = null, $dataLimit = null)
    {
        $user = Helpers::getCustomerInformation($request);
        $id = '"'.$category_id.'"';

        $brandIds = $request->has('brand_ids') ? (is_array($request['brand_ids']) ? $request['brand_ids'] : (json_decode($request['brand_ids'], true) ?? [])) : [];
        $publishingHouses = $request->has('publishing_houses') ? (is_array($request['publishing_houses']) ? $request['publishing_houses'] : (json_decode($request['publishing_houses'], true) ?? [])) : [];
        $productAuthors = $request->has('product_authors') ? (is_array($request['product_authors']) ? $request['product_authors'] : (json_decode($request['product_authors'], true) ?? [])) : [];

        $productIdsForUnknownPublisher = [];
        $productIdsForUnknownAuthor = [];

        if (! empty($publishingHouses) && in_array(0, $publishingHouses)) {
            $knownPublisherProductIds = DigitalProductPublishingHouse::pluck('product_id')->toArray();
            $productIdsForUnknownPublisher = Product::active()->where('product_type', 'digital')
                ->whereNotIn('id', $knownPublisherProductIds)->pluck('id')->toArray();
        }

        if (! empty($productAuthors) && in_array(0, $productAuthors)) {
            $knownAuthorProductIds = DigitalProductAuthor::pluck('product_id')->toArray();
            $productIdsForUnknownAuthor = Product::active()->where('product_type', 'digital')
                ->whereNotIn('id', $knownAuthorProductIds)->pluck('id')->toArray();
        }

        $products = Product::with(['flashDealProducts.flashDeal', 'rating', 'seller.shop', 'tags', 'clearanceSale' => function ($query) {
            return $query->active();
        }])
            ->withCount(['reviews', 'wishList' => function ($query) use ($user) {
                $query->where('customer_id', $user != 'offline' ? $user['id'] : '0');
            }])
            ->active()
            ->where('category_ids', 'like', "%{$id}%")
            ->when($request->has('search') && ! empty($request['search']), function ($query) use ($request) {
                $searchKey = $request['search'];
                $productsIDArray = [];
                $searchProducts = ProductManager::search_products($request, $searchKey);
                if ($searchProducts['products'] == null || getDefaultLanguage() != 'en') {
                    $searchProducts = ProductManager::translated_product_search(base64_encode($searchKey));
                }
                if ($searchProducts['products']) {
                    foreach ($searchProducts['products'] as $product) {
                        $productsIDArray[] = $product->id;
                    }
                }

                $searchName = str_ireplace(['\'', '"', ',', ';', '<', '>', '?', '\\'], ' ', preg_replace('/\s\s+/', ' ', $searchKey));

                return $query->when(! empty($productsIDArray), function ($query) use ($productsIDArray) {
                    return $query->whereIn('id', $productsIDArray);
                })->when(empty($productsIDArray), function ($query) {
                    return $query->whereIn('id', [0]);
                })->orderByRaw('CASE WHEN name LIKE ? THEN 1 ELSE 2 END, LOCATE(?, name), name', ["%{$searchName}%", $searchName]);
            })
            ->when(in_array($request['product_type'] ?? '', ['physical', 'digital']), function ($query) use ($request) {
                return $query->where('product_type', $request['product_type']);
            })
            ->when(! empty($brandIds), function ($query) use ($brandIds) {
                return $query->whereIn('brand_id', $brandIds);
            })
            ->when(! empty($publishingHouses), function ($query) use ($publishingHouses, $productIdsForUnknownPublisher) {
                $list = PublishingHouse::whereIn('id', $publishingHouses)
                    ->with(['publishingHouseProducts'])
                    ->withCount(['publishingHouseProducts' => function ($q) {
                        return $q->whereHas('product', fn ($q) => $q->active());
                    }])->get();

                $ids = [];
                foreach ($list as $group) {
                    foreach ($group->publishingHouseProducts ?? [] as $ph) {
                        $ids[] = $ph->product_id;
                    }
                }
                if (in_array(0, $publishingHouses)) {
                    $ids = array_merge($ids, $productIdsForUnknownPublisher);
                }

                return $query->where('product_type', 'digital')->whereIn('id', $ids);
            })
            ->when(! empty($productAuthors), function ($query) use ($productAuthors, $productIdsForUnknownAuthor) {
                $list = Author::whereIn('id', $productAuthors)
                    ->withCount(['digitalProductAuthor' => function ($q) {
                        return $q->whereHas('product', fn ($q) => $q->active());
                    }])->get();

                $ids = [];
                foreach ($list as $group) {
                    foreach ($group->digitalProductAuthor ?? [] as $item) {
                        $ids[] = $item->product_id;
                    }
                }
                if (in_array(0, $productAuthors)) {
                    $ids = array_merge($ids, $productIdsForUnknownAuthor);
                }

                return $query->where('product_type', 'digital')->whereIn('id', $ids);
            });

        $products = ProductManager::getPriorityWiseCategoryWiseProductsQuery(query: $products, dataLimit: $dataLimit ?? 'all', offset: $request['offset'] ?? 1);

        $currentDate = date('Y-m-d H:i:s');
        $products?->map(function ($product) use ($currentDate) {
            $flashDealStatus = 0;
            $flashDealEndDate = 0;
            if (count($product->flashDealProducts) > 0) {
                $flashDeal = null;
                foreach ($product->flashDealProducts as $flashDealData) {
                    if ($flashDealData->flashDeal) {
                        $flashDeal = $flashDealData->flashDeal;
                    }
                }
                if ($flashDeal) {
                    $startDate = date('Y-m-d H:i:s', strtotime($flashDeal->start_date));
                    $endDate = date('Y-m-d H:i:s', strtotime($flashDeal->end_date));
                    $flashDealStatus = $flashDeal->status == 1 && (($currentDate >= $startDate) && ($currentDate <= $endDate)) ? 1 : 0;
                    $flashDealEndDate = $flashDeal->end_date;
                }
            }
            $product['flash_deal_status'] = $flashDealStatus;
            $product['flash_deal_end_date'] = $flashDealEndDate;

            return $product;
        });

        return $products;
    }
}
