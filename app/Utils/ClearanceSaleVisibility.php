<?php

namespace App\Utils;

use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Enumerable;

class ClearanceSaleVisibility
{
    public static function hideExpired(mixed $products): mixed
    {
        if ($products instanceof Paginator) {
            self::hideExpired($products->getCollection());
        } elseif ($products instanceof Enumerable) {
            $products->each(fn ($product) => self::hideExpired($product));
        } elseif ($products instanceof Model && $products->relationLoaded('clearanceSale')) {
            $clearance = $products->getRelation('clearanceSale');
            if ($clearance && ! $clearance->isCurrentlyActive()) {
                $products->setRelation('clearanceSale', null);
            }
        }

        return $products;
    }
}
