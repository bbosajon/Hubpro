<?php

use App\Services\New\BusinessPageService;
use App\Services\New\Deal\FlashDealService;
use App\Traits\MigrationBackupTrait;
use App\Traits\MigrationIndexTrait;
use App\Traits\MigrationReplacementTrait;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    use MigrationBackupTrait;
    use MigrationIndexTrait;
    use MigrationReplacementTrait;

    private const ADD_CART_SHIPPING_WALLET_INDEXES = '2026_10_19_110200_add_cart_shipping_wallet_indexes';

    private const ADD_REFUND_AND_ORDER_SATELLITE_INDEXES = '2026_10_19_110300_add_refund_and_order_satellite_indexes';

    private const ADD_USER_NOTIFICATION_SEARCH_INDEXES = '2026_10_19_110600_add_user_notification_search_indexes';

    private const ADD_TRANSLATION_JOBS_INDEXES = '2026_10_19_120800_add_translation_jobs_indexes_and_engine_fixes';

    private const MAKE_SETTINGS_KEYS_UNIQUE = '2026_10_19_120900_make_settings_keys_unique';

    private const MAKE_STOREFRONT_SLUGS_UNIQUE = '2026_10_19_121000_make_storefront_slugs_unique';

    private const MERGE_ADMIN_WALLET_ROWS = '2026_10_19_121100_merge_admin_wallet_rows';

    private const REPAIR_EMPTY_AND_DUPLICATE_SLUGS = '2026_10_19_164832_repair_empty_and_duplicate_slugs';

    private const CART_SHIPPING_WALLET_INDEXES = [
        'cart_shippings' => ['cart_shippings_cart_group_id_index' => ['columns' => ['cart_group_id'], 'unique' => false]],
        'seller_wallets' => ['seller_wallets_seller_id_unique' => ['columns' => ['seller_id'], 'unique' => true]],
        'shipping_methods' => ['shipping_methods_creator_type_creator_id_index' => ['columns' => ['creator_type', 'creator_id'], 'unique' => false]],
        'delivery_men' => ['delivery_men_seller_id_index' => ['columns' => ['seller_id'], 'unique' => false]],
    ];

    private const REFUND_AND_ORDER_SATELLITE_INDEXES = [
        'refund_requests' => [
            'refund_requests_order_details_id_index' => ['order_details_id'],
            'refund_requests_order_id_index' => ['order_id'],
            'refund_requests_customer_id_created_at_index' => ['customer_id', 'created_at'],
        ],
        'refund_statuses' => ['refund_statuses_refund_request_id_index' => ['refund_request_id']],
        'refund_transactions' => [
            'refund_transactions_payer_id_index' => ['payer_id'],
            'refund_transactions_order_id_index' => ['order_id'],
        ],
        'order_details_rewards' => ['order_details_rewards_order_id_order_details_id_index' => ['order_id', 'order_details_id']],
        'order_delivery_verifications' => ['order_delivery_verifications_order_id_index' => ['order_id']],
        'order_expected_delivery_histories' => ['order_expected_delivery_histories_order_id_index' => ['order_id']],
        'offline_payments' => ['offline_payments_order_id_index' => ['order_id']],
    ];

    private const USER_NOTIFICATION_SEARCH_INDEXES = [
        'users' => ['users_login_medium_social_id_index' => ['login_medium', 'social_id']],
        'recent_searches' => ['recent_searches_user_type_user_id_index' => ['user_type', 'user_id']],
        'emergency_contacts' => ['emergency_contacts_user_id_index' => ['user_id']],
        'referral_customers' => ['referral_customers_user_id_index' => ['user_id']],
        'notification_seens' => [
            'notification_seens_notification_id_user_id_index' => ['notification_id', 'user_id'],
            'notification_seens_seller_id_index' => ['seller_id'],
        ],
    ];

    private const TRANSLATIONS_INDEX = 'translations_type_locale_key_index';

    private const JOBS_INDEX = 'jobs_queue_reserved_available_index';

    private const JOBS_REDUNDANT_INDEX = 'jobs_queue_index';

    private const SETTINGS_UNIQUES = [
        'business_settings' => ['columns' => ['type'], 'name' => 'business_settings_type_unique', 'redundant' => ['idx_business_settings_type']],
        'addon_settings' => ['columns' => ['key_name', 'settings_type'], 'name' => 'addon_settings_key_name_settings_type_unique', 'redundant' => ['payment_settings_id_index']],
        'login_setups' => ['columns' => ['key'], 'name' => 'login_setups_key_unique', 'redundant' => []],
        'soft_credentials' => ['columns' => ['key'], 'name' => 'soft_credentials_key_unique', 'redundant' => []],
    ];

    private const STOREFRONT_UNIQUES = [
        'shops' => ['columns' => ['slug'], 'name' => 'shops_slug_unique'],
        'business_pages' => ['columns' => ['slug'], 'name' => 'business_pages_slug_unique'],
        'shipping_types' => ['columns' => ['seller_id', 'context'], 'name' => 'shipping_types_seller_id_context_unique'],
    ];

    private const CATEGORIES_SLUG_UNIQUE = 'categories_scope_slug_unique';

    private const FLASH_DEALS_SLUG_UNIQUE = 'flash_deals_slug_unique';

    private const ADMIN_WALLETS_UNIQUE = 'admin_wallets_admin_id_unique';

    public function up(): void
    {
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_CART_SHIPPING_WALLET_INDEXES, step: fn () => $this->addCartShippingWalletIndexes());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_REFUND_AND_ORDER_SATELLITE_INDEXES, step: fn () => $this->addIndexesUnlessLeftPrefixCovered(indexesByTable: self::REFUND_AND_ORDER_SATELLITE_INDEXES));
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_USER_NOTIFICATION_SEARCH_INDEXES, step: function (): void {
            $this->addIndexesUnlessLeftPrefixCovered(indexesByTable: self::USER_NOTIFICATION_SEARCH_INDEXES);
            $this->makeRecentSearchBusinessModuleRequired();
        });
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_TRANSLATION_JOBS_INDEXES, step: fn () => $this->addTranslationAndJobsIndexes());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::MAKE_SETTINGS_KEYS_UNIQUE, step: fn () => $this->makeSettingsKeysUnique());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::MAKE_STOREFRONT_SLUGS_UNIQUE, step: fn () => $this->makeStorefrontSlugsUnique());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::MERGE_ADMIN_WALLET_ROWS, step: fn () => $this->mergeAdminWalletRows());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::REPAIR_EMPTY_AND_DUPLICATE_SLUGS, step: fn () => $this->repairBusinessPageAndFlashDealSlugs());
    }

    public function down(): void
    {
        $this->dropIndexesNamed(table: 'admin_wallets', names: [self::ADMIN_WALLETS_UNIQUE]);
        $this->dropIndexesNamed(table: 'categories', names: [self::CATEGORIES_SLUG_UNIQUE]);
        $this->dropIndexesNamed(table: 'flash_deals', names: [self::FLASH_DEALS_SLUG_UNIQUE]);

        foreach (self::STOREFRONT_UNIQUES as $table => $unique) {
            $this->dropIndexesNamed(table: $table, names: [$unique['name']]);
        }

        foreach (self::SETTINGS_UNIQUES as $table => $unique) {
            $this->dropIndexesNamed(table: $table, names: [$unique['name']]);
        }

        $this->dropIndexesNamed(table: 'translations', names: [self::TRANSLATIONS_INDEX]);
        $this->dropIndexesNamed(table: 'jobs', names: [self::JOBS_INDEX]);

        foreach ([...self::USER_NOTIFICATION_SEARCH_INDEXES, ...self::REFUND_AND_ORDER_SATELLITE_INDEXES] as $table => $indexes) {
            $this->dropIndexesNamed(table: $table, names: array_keys($indexes));
        }

        foreach (self::CART_SHIPPING_WALLET_INDEXES as $table => $indexes) {
            $this->dropIndexesNamed(table: $table, names: array_keys($indexes));
        }
    }

    private function dropIndexesNamed(string $table, array $names): void
    {
        foreach ($names as $name) {
            if (Schema::hasTable($table) && Schema::hasIndex($table, $name)) {
                DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$name}`");
            }
        }
    }

    private function addCartShippingWalletIndexes(): void
    {
        foreach (self::CART_SHIPPING_WALLET_INDEXES as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($indexes as $name => $index) {
                $columns = $index['columns'];

                if (! Schema::hasColumns($table, $columns) || $this->hasIndexNamedOrOn(table: $table, name: $name, columns: $columns, isUnique: $index['unique'])) {
                    continue;
                }

                if ($index['unique'] && $this->countDuplicateGroups(table: $table, columns: $columns) > 0) {
                    Log::warning("Skipped UNIQUE {$name} on {$table}(".implode(', ', $columns).'): duplicate group(s) present');

                    continue;
                }

                Schema::table($table, fn (Blueprint $blueprint) => $index['unique'] ? $blueprint->unique($columns, $name) : $blueprint->index($columns, $name));
            }
        }
    }

    private function hasIndexNamedOrOn(string $table, string $name, array $columns, bool $isUnique): bool
    {
        return collect(Schema::getIndexes($table))->contains(
            fn (array $index): bool => $index['name'] === $name || ($index['columns'] === $columns && (! $isUnique || $index['unique'])),
        );
    }

    private function countDuplicateGroups(string $table, array $columns): int
    {
        return DB::query()
            ->fromSub(
                DB::table($table)->select($columns)->where(function (Builder $query) use ($columns): void {
                    foreach ($columns as $column) {
                        $query->whereNotNull($column);
                    }
                })->groupBy($columns)->havingRaw('COUNT(*) > 1'),
                'duplicate_groups',
            )
            ->count();
    }

    private function addIndexesUnlessLeftPrefixCovered(array $indexesByTable): void
    {
        foreach ($indexesByTable as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $pendingIndexes = array_filter(
                $indexes,
                fn (array $columns): bool => Schema::hasColumns($table, $columns) && ! $this->isLeftPrefixCovered(table: $table, columns: $columns),
            );

            if ($pendingIndexes === []) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($pendingIndexes): void {
                foreach ($pendingIndexes as $name => $columns) {
                    $blueprint->index($columns, $name);
                }
            });
        }
    }

    private function makeRecentSearchBusinessModuleRequired(): void
    {
        if (! Schema::hasTable('recent_searches') || ! Schema::hasColumn('recent_searches', 'business_module')) {
            return;
        }

        $column = collect(Schema::getColumns('recent_searches'))->firstWhere('name', 'business_module');

        if ($column['nullable'] === false) {
            return;
        }

        DB::table('recent_searches')->whereNull('business_module')->update(['business_module' => 'retail']);
        DB::statement("ALTER TABLE `recent_searches` MODIFY `business_module` VARCHAR(20) NOT NULL DEFAULT 'retail'");
    }

    private function addTranslationAndJobsIndexes(): void
    {
        $this->addIndexInPlace(table: 'translations', index: self::TRANSLATIONS_INDEX, definition: '(`translationable_type`(191), `locale`, `key`)');
        $this->addIndexInPlace(table: 'jobs', index: self::JOBS_INDEX, definition: '(`queue`, `reserved_at`, `available_at`)');
        $this->dropIndexIfCovered(table: 'jobs', index: self::JOBS_REDUNDANT_INDEX);
    }

    private function addIndexInPlace(string $table, string $index, string $definition): void
    {
        if (! Schema::hasTable($table) || Schema::hasIndex($table, $index)) {
            return;
        }

        DB::statement("ALTER TABLE `{$table}` ADD INDEX `{$index}` {$definition}, ALGORITHM=INPLACE, LOCK=NONE");
    }

    private function makeSettingsKeysUnique(): void
    {
        foreach (self::SETTINGS_UNIQUES as $table => $unique) {
            if (! Schema::hasTable($table) || ! Schema::hasColumns($table, $unique['columns'])) {
                Log::warning("make_settings_keys_unique: {$table} or its key columns missing, skipped");

                continue;
            }

            if ($this->hasUniqueOn(table: $table, columns: $unique['columns'])) {
                $this->dropRedundantIndexes(table: $table, indexes: $unique['redundant']);

                continue;
            }

            if (! $this->removeSurplusRows(table: $table, keyColumns: $unique['columns'])) {
                continue;
            }

            $isUniqueAdded = $this->applyConstraint(
                table: $table,
                constraint: $unique['name'],
                alteration: fn () => Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unique($unique['columns'], $unique['name'])),
            );

            if ($isUniqueAdded) {
                $this->dropRedundantIndexes(table: $table, indexes: $unique['redundant']);
            }
        }
    }

    private function dropRedundantIndexes(string $table, array $indexes): void
    {
        foreach ($indexes as $index) {
            if (Schema::hasIndex($table, $index)) {
                $this->applyConstraint(table: $table, constraint: $index, alteration: fn () => Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($index)));
            }
        }
    }

    private function removeSurplusRows(string $table, array $keyColumns): bool
    {
        $surplusRows = DB::table($table.' as surplus')
            ->select('surplus.*')
            ->whereExists(function (Builder $query) use ($table, $keyColumns): void {
                $query->selectRaw('1')->from($table.' as kept')->whereColumn('kept.id', '<', 'surplus.id');

                foreach ($keyColumns as $column) {
                    $query->whereColumn("kept.{$column}", "surplus.{$column}");
                }
            });

        $deleted = 0;
        $isBackedUp = $this->backUpInChunks(
            rows: $surplusRows,
            table: $table,
            change: function (Collection $chunk) use ($table, &$deleted): void {
                $deleted += DB::table($table)->whereIn('id', $chunk->pluck('id')->all())->delete();
            },
            idColumn: 'surplus.id',
        );

        if (! $isBackedUp) {
            Log::warning("{$table}: duplicate rows kept and unique not added, backup failed", ['deleted' => $deleted]);

            return false;
        }

        if ($deleted > 0) {
            Log::warning("{$table}: duplicate rows deleted, lowest id kept", ['deleted' => $deleted]);
        }

        return true;
    }

    private function makeStorefrontSlugsUnique(): void
    {
        if ($this->fillEmptySlugs(table: 'categories', nameColumn: 'name', fallbackStem: 'category')
            && $this->resolveDuplicateSlugs(table: 'categories', scopeColumns: ['business_module'])) {
            $this->addUniqueWhenNoDuplicates(table: 'categories', columns: ['business_module', 'slug'], name: self::CATEGORIES_SLUG_UNIQUE);
        }

        if ($this->fillEmptySlugs(table: 'flash_deals', nameColumn: 'title', fallbackStem: 'flash-deal')
            && $this->resolveDuplicateSlugs(table: 'flash_deals', scopeColumns: [])) {
            $this->addUniqueWhenNoDuplicates(table: 'flash_deals', columns: ['slug'], name: self::FLASH_DEALS_SLUG_UNIQUE);
        }

        foreach (self::STOREFRONT_UNIQUES as $table => $unique) {
            $this->addUniqueWhenNoDuplicates(table: $table, columns: $unique['columns'], name: $unique['name']);
        }
    }

    private function fillEmptySlugs(string $table, string $nameColumn, string $fallbackStem): bool
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'slug') || ! Schema::hasColumn($table, $nameColumn)) {
            return true;
        }

        $slugLength = $this->slugLength(table: $table);
        $isBackedUp = $this->backUpInChunks(
            rows: DB::table($table)->where(fn (Builder $query) => $query->whereNull('slug')->orWhere('slug', '')),
            table: $table,
            change: function (Collection $chunk) use ($table, $nameColumn, $fallbackStem, $slugLength): void {
                foreach ($chunk as $row) {
                    $nameSlug = Str::slug((string) $row->{$nameColumn});
                    $newSlug = $this->nextFreeSlug(table: $table, base: $nameSlug === '' ? $fallbackStem : $nameSlug, slugLength: $slugLength, isBaseTaken: false);
                    DB::table($table)->where('id', $row->id)->update(['slug' => $newSlug]);
                    Log::warning('Empty slug filled before UNIQUE key', ['table' => $table, 'id' => $row->id, 'new_slug' => $newSlug]);
                }
            },
        );

        if (! $isBackedUp) {
            Log::warning('Empty slugs kept and UNIQUE key skipped, backup failed', ['table' => $table]);
        }

        return $isBackedUp;
    }

    private function resolveDuplicateSlugs(string $table, array $scopeColumns): bool
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'slug') || ! Schema::hasColumns($table, $scopeColumns)) {
            return true;
        }

        $groupColumns = [...$scopeColumns, 'slug'];
        $surplusRows = DB::table($table.' as surplus')
            ->select('surplus.*')
            ->whereExists(function (Builder $query) use ($table, $groupColumns): void {
                $query->selectRaw('1')->from($table.' as kept')->whereColumn('kept.id', '<', 'surplus.id');

                foreach ($groupColumns as $column) {
                    $query->whereColumn("kept.{$column}", "surplus.{$column}");
                }
            });

        $slugLength = $this->slugLength(table: $table);
        $isBackedUp = $this->backUpInChunks(
            rows: $surplusRows,
            table: $table,
            change: function (Collection $chunk) use ($table, $slugLength): void {
                foreach ($chunk as $row) {
                    $newSlug = $this->nextFreeSlug(table: $table, base: $row->slug, slugLength: $slugLength, isBaseTaken: true);
                    DB::table($table)->where('id', $row->id)->update(['slug' => $newSlug]);
                    Log::warning('Duplicate slug re-slugged before UNIQUE key', ['table' => $table, 'id' => $row->id, 'old_slug' => $row->slug, 'new_slug' => $newSlug]);
                }
            },
            idColumn: 'surplus.id',
        );

        if (! $isBackedUp) {
            Log::warning('Duplicate slugs kept and UNIQUE key skipped, backup failed', ['table' => $table]);
        }

        return $isBackedUp;
    }

    private function nextFreeSlug(string $table, string $base, ?int $slugLength, bool $isBaseTaken): string
    {
        $count = $isBaseTaken ? 2 : 1;

        do {
            $suffix = $count === 1 ? '' : '-'.str_pad((string) $count, 2, '0', STR_PAD_LEFT);
            $stem = $slugLength === null ? $base : rtrim(mb_substr($base, 0, $slugLength - mb_strlen($suffix)), '-');
            $candidate = $stem.$suffix;
            $count++;
        } while (DB::table($table)->where('slug', $candidate)->exists());

        return $candidate;
    }

    private function slugLength(string $table): ?int
    {
        $length = DB::table('information_schema.columns')
            ->where('table_schema', DB::raw('DATABASE()'))
            ->where('table_name', $table)
            ->where('column_name', 'slug')
            ->value('character_maximum_length');

        return $length === null ? null : (int) $length;
    }

    private function addUniqueWhenNoDuplicates(string $table, array $columns, string $name): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumns($table, $columns) || $this->hasUniqueOn(table: $table, columns: $columns)) {
            return;
        }

        $duplicateGroups = $this->countDuplicateGroups(table: $table, columns: $columns);

        if ($duplicateGroups > 0) {
            Log::warning('UNIQUE key skipped because duplicate rows remain', ['table' => $table, 'columns' => $columns, 'duplicate_groups' => $duplicateGroups]);

            return;
        }

        $this->applyConstraint(table: $table, constraint: $name, alteration: fn () => Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unique($columns, $name)));
    }

    private function mergeAdminWalletRows(): void
    {
        if (! Schema::hasTable('admin_wallets') || ! Schema::hasColumn('admin_wallets', 'admin_id')) {
            Log::warning('admin_wallets merge skipped: table or admin_id column missing');

            return;
        }

        if (Schema::hasIndex('admin_wallets', self::ADMIN_WALLETS_UNIQUE) || ! $this->removeSurplusRows(table: 'admin_wallets', keyColumns: ['admin_id'])) {
            return;
        }

        $this->applyConstraint(
            table: 'admin_wallets',
            constraint: self::ADMIN_WALLETS_UNIQUE,
            alteration: fn () => Schema::table('admin_wallets', fn (Blueprint $blueprint) => $blueprint->unique('admin_id', self::ADMIN_WALLETS_UNIQUE)),
        );
    }

    private function repairBusinessPageAndFlashDealSlugs(): void
    {
        if (Schema::hasColumn('business_pages', 'slug')) {
            app(BusinessPageService::class)->repairSlugs();
        }

        if (Schema::hasColumn('flash_deals', 'slug')) {
            app(FlashDealService::class)->repairSlugs();
        }
    }
};
