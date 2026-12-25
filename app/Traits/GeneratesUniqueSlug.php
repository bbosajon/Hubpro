<?php

namespace App\Traits;

use App\Models\Brand;
use App\Models\BusinessPage;
use App\Models\Category;
use App\Models\FlashDeal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

trait GeneratesUniqueSlug
{
    private static array $slugColumnLengths = [];

    public function generateModelUniqueSlug(?string $name = null, ?string $type = null, ?int $id = null): string
    {
        if ($type === null) {
            throw new InvalidArgumentException('A slug type is required.');
        }

        $modelClass = $this->resolveModelClass($type);

        return $this->uniqueSlug(
            base: slugFromText(text: $name, fallback: strtolower($type)),
            query: $modelClass::withoutGlobalScopes(),
            ignoreId: $id,
            maxLength: $this->slugColumnLength(modelClass: $modelClass),
        );
    }

    protected function uniqueSlug(string $base, Builder $query, ?int $ignoreId = null, ?int $maxLength = null): string
    {
        $stem = $this->trimSlug(slug: $base, length: $maxLength);
        $slug = $stem;
        $count = 2;

        while ($this->slugExists(slug: $slug, query: $query, ignoreId: $ignoreId)) {
            $suffix = '-'.str_pad((string) $count, 2, '0', STR_PAD_LEFT);
            $stemLength = $maxLength === null ? null : $maxLength - mb_strlen($suffix);
            $slug = $this->trimSlug(slug: $stem, length: $stemLength).$suffix;
            $count++;
        }

        return $slug;
    }

    protected function uniqueRandomSuffixSlug(?string $text, string $fallback, Builder $query, ?int $ignoreId = null, int $suffixLength = 6): string
    {
        $base = slugFromText(text: $text, fallback: $fallback);

        do {
            $slug = $base.'-'.Str::random($suffixLength);
        } while ($this->slugExists(slug: $slug, query: $query, ignoreId: $ignoreId));

        return $slug;
    }

    protected function repairEmptyAndDuplicateSlugs(Builder $query, string $textColumn, string $fallback): int
    {
        $takenSlugs = [];
        $repaired = 0;

        foreach ((clone $query)->orderBy('id')->get(['id', $textColumn, 'slug']) as $row) {
            $slug = (string) $row->getRawOriginal('slug');

            if ($slug !== '' && ! isset($takenSlugs[$slug])) {
                $takenSlugs[$slug] = true;

                continue;
            }

            $slug = $this->uniqueSlug(base: slugFromText(text: $row->getRawOriginal($textColumn), fallback: $fallback), query: $query, ignoreId: $row->id);
            (clone $query)->whereKey($row->id)->update(['slug' => $slug]);
            $takenSlugs[$slug] = true;
            $repaired++;
        }

        return $repaired;
    }

    private function slugExists(string $slug, Builder $query, ?int $ignoreId): bool
    {
        return (clone $query)
            ->where('slug', $slug)
            ->when($ignoreId !== null, fn (Builder $builder) => $builder->whereKeyNot($ignoreId))
            ->exists();
    }

    private function resolveModelClass(string $type): string
    {
        return match (strtolower($type)) {
            'brand' => Brand::class,
            'category' => Category::class,
            'flash_deal' => FlashDeal::class,
            'business_page' => BusinessPage::class,
            default => throw new InvalidArgumentException("Unknown slug type: {$type}"),
        };
    }

    private function slugColumnLength(string $modelClass): ?int
    {
        if (! array_key_exists($modelClass, self::$slugColumnLengths)) {
            $model = new $modelClass;

            $column = $model instanceof Model ? $model->getConnection()->selectOne(
                'SELECT c.character_maximum_length AS slug_length FROM information_schema.columns AS c WHERE c.table_schema = DATABASE() AND c.table_name = ? AND c.column_name = ?',
                [$model->getTable(), 'slug']
            ) : null;

            self::$slugColumnLengths[$modelClass] = $column?->slug_length === null ? null : (int) $column->slug_length;
        }

        return self::$slugColumnLengths[$modelClass];
    }

    private function trimSlug(string $slug, ?int $length): string
    {
        return $length === null ? $slug : rtrim(mb_substr($slug, 0, $length), '-');
    }
}
