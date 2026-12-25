<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductRetail extends Model
{
    protected $table = 'products_retail';

    protected $fillable = [
        'product_id',
        'digital_product_type',
        'digital_file_ready',
        'digital_file_ready_storage_type',
        'digital_product_file_types',
        'digital_product_extensions',
        'preview_file',
        'preview_file_storage_type',
        'preview_file_size',
        'preview_file_mime_type',
        'featured',
        'flash_deal',
        'color_image',
        'variation',
        'purchase_price',
    ];

    protected $casts = [
        'product_id' => 'integer',
        'digital_product_type' => 'string',
        'digital_file_ready' => 'string',
        'digital_file_ready_storage_type' => 'string',
        'digital_product_file_types' => 'array',
        'digital_product_extensions' => 'array',
        'preview_file' => 'string',
        'preview_file_size' => 'integer',
        'preview_file_mime_type' => 'string',
        'featured' => 'integer',
        'flash_deal' => 'integer',
        'purchase_price' => 'float',
        'lowest_variation_stock' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $retailDetail): void {
            $retailDetail->lowest_variation_stock = self::getLowestVariationStock(variation: $retailDetail->variation);
        });
    }

    public static function getLowestVariationStock(mixed $variation): ?int
    {
        $variations = is_array($variation) ? $variation : json_decode((string) $variation, true);
        $quantities = is_array($variations)
            ? array_map(fn (array $entry): int => (int) ($entry['qty'] ?? 0), array_filter($variations, 'is_array'))
            : [];

        return $quantities === [] ? null : min($quantities);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }
}
