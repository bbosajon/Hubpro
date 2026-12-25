<?php

namespace Database\Seeders\LoadTest\Scenario\Builders;

use App\Enums\BusinessModule;
use Database\Seeders\LoadTest\Scenario\ImagePool;
use Database\Seeders\LoadTest\Scenario\Vocabulary;

class CatalogBuilder extends Builder
{
    public const ATTRIBUTE_OPTIONS = [
        'Size' => ['S', 'M', 'L', 'XL', 'XXL'],
        'Material' => ['Cotton', 'Leather', 'Steel', 'Wood', 'Plastic'],
        'Storage' => ['64GB', '128GB', '256GB', '512GB'],
        'Weight' => ['250g', '500g', '1kg', '2kg', '5kg'],
        'Pack Size' => ['Single', 'Pack of 3', 'Pack of 6', 'Pack of 12'],
        'Style' => ['Regular', 'Slim', 'Classic', 'Sport'],
    ];

    public const CATEGORY_TYPE = 'App\Models\Category';

    public const BRAND_TYPE = 'App\Models\Brand';

    private const ROOT_LEVEL = 0;

    private const SUB_LEVEL = 1;

    private const SUB_SUB_LEVEL = 2;

    private const SUB_SUB_PER_SUB = 2;

    private const PUBLISHER_SUFFIXES = ['Press', 'Publishing', 'Books', 'Media', 'House'];

    public function name(): string
    {
        return 'catalog';
    }

    public function primaryTable(): string
    {
        return 'categories';
    }

    public function tables(): array
    {
        return ['attributes', 'categories', 'brands', 'tags', 'authors', 'publishing_houses', 'translations'];
    }

    public function plannedRowCount(): int
    {
        $roots = $this->volume->count('retail_root_categories') + $this->volume->count('wholesale_root_categories');
        $brands = $this->volume->count('retail_brands') + $this->volume->count('wholesale_brands');

        return (int) ($roots * 28 * 4 + $brands * 2 + $this->volume->count('tags') + $this->volume->count('authors') + $this->volume->count('publishing_houses'));
    }

    public function build(): void
    {
        foreach ([BusinessModule::RETAIL, BusinessModule::WHOLESALE] as $businessModule) {
            $this->buildAttributes($businessModule);
            $this->buildCategories(businessModule: $businessModule, rootCount: $this->volume->count($businessModule.'_root_categories'));
            $this->buildBrands(businessModule: $businessModule, count: $this->volume->count($businessModule.'_brands'));
        }

        $this->buildTags();
        $this->buildNamedRows(table: 'authors', names: $this->authorNames());
        $this->buildNamedRows(table: 'publishing_houses', names: $this->publisherNames());
    }

    private function buildAttributes(string $businessModule): void
    {
        $createdAt = $this->timeline->startOfHistory();

        foreach (array_keys(self::ATTRIBUTE_OPTIONS) as $attributeName) {
            $this->writer->add('attributes', [
                'business_module' => $businessModule,
                'name' => $attributeName,
                ...$this->timestamps($createdAt),
            ]);
        }
    }

    private function buildCategories(string $businessModule, int $rootCount): void
    {
        $departments = Vocabulary::departmentNames();
        $audiences = array_keys(Vocabulary::CATEGORY_AUDIENCES);

        for ($rootIndex = 0; $rootIndex < max($rootCount, count($departments)); $rootIndex++) {
            $department = $departments[$rootIndex % count($departments)];
            $audienceRound = intdiv($rootIndex, count($departments));
            $audience = $audiences[$audienceRound % count($audiences)];
            $edition = intdiv($audienceRound, count($audiences));
            $rootName = $this->composeName([$audience, $department, $edition > 0 ? 'Collection '.($edition + 1) : '']);
            $rootLocales = $this->composeLocales([Vocabulary::CATEGORY_AUDIENCES[$audience], Vocabulary::DEPARTMENTS[$department]['locales']]);

            $rootId = $this->addCategory(businessModule: $businessModule, name: $rootName, locales: $rootLocales, parentId: 0, level: self::ROOT_LEVEL, priority: $rootIndex + 1);
            $this->buildSubCategories(businessModule: $businessModule, department: $department, rootId: $rootId, rootName: $rootName, rootLocales: $rootLocales);
        }
    }

    private function buildSubCategories(string $businessModule, string $department, int $rootId, string $rootName, array $rootLocales): void
    {
        $groups = [];

        foreach (Vocabulary::DEPARTMENTS[$department]['nouns'] as $noun => $locales) {
            $groups[$noun] = $locales;
        }

        foreach (Vocabulary::SUB_CATEGORY_GROUPS as $group => $locales) {
            $groups[$group] = $locales;
        }

        $priority = 1;

        foreach ($groups as $group => $groupLocales) {
            $subName = $rootName.' '.$group;
            $subLocales = $this->composeLocales([$rootLocales, $groupLocales]);
            $subId = $this->addCategory(businessModule: $businessModule, name: $subName, locales: $subLocales, parentId: $rootId, level: self::SUB_LEVEL, priority: $priority++);

            foreach ($this->random->pickMany(array_keys(Vocabulary::SUB_SUB_CATEGORY_GROUPS), self::SUB_SUB_PER_SUB) as $leafPriority => $leafGroup) {
                $this->addCategory(
                    businessModule: $businessModule,
                    name: $subName.' - '.$leafGroup,
                    locales: $this->composeLocales([$subLocales, Vocabulary::SUB_SUB_CATEGORY_GROUPS[$leafGroup]], ' - '),
                    parentId: $subId,
                    level: self::SUB_SUB_LEVEL,
                    priority: $leafPriority + 1,
                );
            }
        }
    }

    private function addCategory(string $businessModule, string $name, array $locales, int $parentId, int $level, int $priority): int
    {
        $id = $this->writer->nextId('categories');
        $createdAt = $this->timeline->between($this->timeline->startOfHistory(), $this->timeline->daysAgo(400));

        $this->writer->add('categories', [
            'id' => $id,
            'business_module' => $businessModule,
            'name' => $name,
            'slug' => $this->slugify($name, $id),
            'icon' => $level === self::ROOT_LEVEL ? $this->images->pick(ImagePool::CATEGORY) : null,
            'icon_storage_type' => self::STORAGE_PUBLIC,
            'parent_id' => $parentId,
            'position' => $level,
            ...$this->timestamps($createdAt),
            'home_status' => $level === self::ROOT_LEVEL && $this->random->chance(0.15) ? 1 : 0,
            'auction_home_status' => $level === self::ROOT_LEVEL && $businessModule === BusinessModule::RETAIL && $this->random->chance(0.1) ? 1 : 0,
            'priority' => $priority,
        ]);

        $this->addTranslations(type: self::CATEGORY_TYPE, id: $id, key: 'name', values: $locales);

        return $id;
    }

    private function buildBrands(string $businessModule, int $count): void
    {
        $offset = $businessModule === BusinessModule::RETAIL ? 0 : $this->volume->count('retail_brands');

        for ($index = 0; $index < $count; $index++) {
            $id = $this->writer->nextId('brands');
            $name = $this->brandName($offset + $index);
            $createdAt = $this->timeline->between($this->timeline->startOfHistory(), $this->timeline->daysAgo(30));

            $this->writer->add('brands', [
                'id' => $id,
                'business_module' => $businessModule,
                'name' => $name,
                'slug' => $this->slugify($name, $id),
                'image' => $this->images->pick(ImagePool::BRAND),
                'image_storage_type' => self::STORAGE_PUBLIC,
                'image_alt_text' => $name.' logo',
                'status' => $this->random->chance(0.95) ? 1 : 0,
                ...$this->timestamps($createdAt),
            ]);

            if ($this->random->chance(0.3)) {
                $this->addTranslations(type: self::BRAND_TYPE, id: $id, key: 'name', values: array_fill_keys(Vocabulary::LOCALES, $name));
            }
        }
    }

    private function brandName(int $index): string
    {
        $prefixes = Vocabulary::BRAND_PREFIXES;
        $suffixes = Vocabulary::BRAND_SUFFIXES;
        $tails = Vocabulary::BRAND_TAILS;
        $combinations = count($prefixes) * count($suffixes) * count($tails);
        $position = ($index * 7919) % $combinations;
        $edition = intdiv($index, $combinations);

        $name = $prefixes[$position % count($prefixes)]
            .$suffixes[intdiv($position, count($prefixes)) % count($suffixes)]
            .$tails[intdiv($position, count($prefixes) * count($suffixes)) % count($tails)];

        return $edition > 0 ? $name.' '.($edition + 1) : $name;
    }

    private function buildTags(): void
    {
        $tags = [];

        foreach (Vocabulary::departmentNames() as $department) {
            foreach (Vocabulary::nounsOf($department) as $noun) {
                $tags[] = strtolower($noun);

                foreach (array_keys(Vocabulary::ADJECTIVES) as $adjective) {
                    $tags[] = strtolower($adjective.' '.$noun);

                    foreach (Vocabulary::SEARCH_EXTRAS as $extra) {
                        $tags[] = strtolower($extra.' '.$adjective.' '.$noun);
                    }
                }
            }
        }

        $count = $this->volume->count('tags');

        for ($index = 0; $index < $count; $index++) {
            $edition = intdiv($index, count($tags));
            $createdAt = $this->timeline->moment();

            $this->writer->add('tags', [
                'tag' => $tags[$index % count($tags)].($edition > 0 ? ' '.($edition + 1) : ''),
                'visit_count' => $this->random->skewedIndex(5000, 4.0),
                ...$this->timestamps($createdAt),
            ]);
        }
    }

    private function authorNames(): array
    {
        $names = [];

        for ($index = 0; $index < $this->volume->count('authors'); $index++) {
            $names[] = $this->firstName().' '.$this->lastName();
        }

        return $names;
    }

    private function publisherNames(): array
    {
        $names = [];

        for ($index = 0; $index < $this->volume->count('publishing_houses'); $index++) {
            $names[] = $this->random->pick(Vocabulary::BRAND_PREFIXES).' '.$this->random->pick(self::PUBLISHER_SUFFIXES);
        }

        return $names;
    }

    private function buildNamedRows(string $table, array $names): void
    {
        foreach ($names as $name) {
            $this->writer->add($table, ['name' => $name, ...$this->timestamps($this->timeline->startOfHistory())]);
        }
    }

    private function addTranslations(string $type, int $id, string $key, array $values): void
    {
        foreach (Vocabulary::LOCALES as $locale) {
            $this->writer->add('translations', [
                'translationable_type' => $type,
                'translationable_id' => $id,
                'locale' => $locale,
                'key' => $key,
                'value' => $values[$locale],
            ]);
        }
    }

    private function composeName(array $parts): string
    {
        return trim(implode(' ', array_filter($parts, static fn (string $part): bool => $part !== '')));
    }

    private function composeLocales(array $localeSets, string $glue = ' '): array
    {
        $composed = [];

        foreach (Vocabulary::LOCALES as $locale) {
            $parts = array_filter(array_map(static fn (array $set): string => $set[$locale] ?? '', $localeSets), static fn (string $part): bool => $part !== '');
            $composed[$locale] = implode($glue, $parts);
        }

        return $composed;
    }
}
