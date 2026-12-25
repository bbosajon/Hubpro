<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Models\BusinessSetting;
use App\Models\Order;
use App\Models\Product;
use App\Services\Cache\AppCache;
use App\Services\New\BusinessSettingService;
use App\Services\New\OrderDetailService;
use App\Utils\RequestMemo;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;
use Tests\Feature\Cache\Concerns\CountsGroupRotations;
use Tests\TestCase;

class NarrowInvalidationTest extends TestCase
{
    use CountsGroupRotations;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();

        foreach (CacheGroup::ALL as $group) {
            AppCache::remember(group: $group, key: 'probes.narrow-invalidation', build: fn (): string => 'warm');
        }
    }

    public function test_saving_a_cosmetic_setting_leaves_catalog_and_content_untouched(): void
    {
        $before = $this->groupVersions();

        app(BusinessSettingService::class)->updateOrInsert(params: ['type' => 'primary_color'], data: ['value' => '#1455AC']);

        $after = $this->groupVersions();

        $this->assertGreaterThan($before[CacheGroup::SETTINGS], $after[CacheGroup::SETTINGS]);
        $this->assertSame(array_intersect_key($before, array_flip(CacheGroup::CATALOG_GROUPS)), array_intersect_key($after, array_flip(CacheGroup::CATALOG_GROUPS)));
        $this->assertSame($before[CacheGroup::CONTENT], $after[CacheGroup::CONTENT]);
        $this->assertSame($before[CacheGroup::PRODUCTS], $after[CacheGroup::PRODUCTS]);
        $this->assertSame($before[CacheGroup::SHOPS], $after[CacheGroup::SHOPS]);
    }

    public function test_saving_a_product_visibility_setting_bumps_products_but_not_catalog_or_content(): void
    {
        foreach (BusinessSettingService::PRODUCT_VISIBILITY_SETTINGS as $type) {
            $before = $this->groupVersions();

            app(BusinessSettingService::class)->updateOrInsert(params: ['type' => $type], data: ['value' => '0']);

            $after = $this->groupVersions();

            $this->assertSame(1, $after[CacheGroup::PRODUCTS] - $before[CacheGroup::PRODUCTS], "{$type} must bump the products group once.");
            $this->assertSame(array_intersect_key($before, array_flip(CacheGroup::CATALOG_GROUPS)), array_intersect_key($after, array_flip(CacheGroup::CATALOG_GROUPS)), "{$type} must leave the catalog groups alone.");
            $this->assertSame($before[CacheGroup::CONTENT], $after[CacheGroup::CONTENT], "{$type} must leave the content group alone.");
        }
    }

    public function test_a_model_save_rotates_only_the_settings_group_whatever_the_setting_type(): void
    {
        foreach (['primary_color' => '#'.substr(uniqid(), -6), 'temporary_close' => json_encode(['status' => 0, 'probe' => uniqid()])] as $type => $value) {
            $before = $this->groupVersions();

            BusinessSetting::query()->updateOrCreate(['type' => $type], ['value' => $value]);

            $after = $this->groupVersions();

            $this->assertSame(1, $after[CacheGroup::SETTINGS] - $before[CacheGroup::SETTINGS], "{$type} must rotate the settings group once.");

            foreach (array_diff(CacheGroup::ALL, [CacheGroup::SETTINGS]) as $group) {
                $this->assertSame($before[$group], $after[$group], "A model save of {$type} must leave [{$group}] to BusinessSettingService.");
            }
        }
    }

    public function test_ten_row_settings_save_in_a_transaction_bumps_the_settings_group_once(): void
    {
        $before = $this->groupVersions();

        DB::transaction(function (): void {
            $this->saveTenSettings();
        });

        $after = $this->groupVersions();

        $this->assertSame(1, $after[CacheGroup::SETTINGS] - $before[CacheGroup::SETTINGS]);
    }

    public function test_a_nested_transaction_commit_then_outer_rollback_does_not_stall_later_invalidation(): void
    {
        try {
            DB::transaction(function (): void {
                DB::transaction(function (): void {
                    AppCache::forgetGroup(CacheGroup::SETTINGS);
                });

                throw new RuntimeException('force outer rollback');
            });
        } catch (RuntimeException) {
        }

        $before = $this->groupVersions();

        AppCache::forgetGroup(CacheGroup::SETTINGS);

        $after = $this->groupVersions();

        $this->assertSame(1, $after[CacheGroup::SETTINGS] - $before[CacheGroup::SETTINGS], 'A later, independent forgetGroup() call must not be silently dropped after an earlier nested-transaction rollback discarded the inner commit callback.');
    }

    public function test_settings_saved_in_a_web_request_rotate_the_settings_group_before_the_response_and_leave_catalog_alone(): void
    {
        $consoleFlag = new ReflectionProperty(Application::class, 'isRunningInConsole');
        $wasRunningInConsole = $consoleFlag->getValue($this->app);
        $consoleFlag->setValue($this->app, false);

        try {
            $before = $this->groupVersions();

            $this->saveTenSettings();

            $this->assertGreaterThan($before[CacheGroup::SETTINGS], $this->groupVersions()[CacheGroup::SETTINGS]);

            $this->app->terminate();
        } finally {
            $consoleFlag->setValue($this->app, $wasRunningInConsole);
        }

        $after = $this->groupVersions();

        $this->assertSame(array_intersect_key($before, array_flip(CacheGroup::CATALOG_GROUPS)), array_intersect_key($after, array_flip(CacheGroup::CATALOG_GROUPS)));
        $this->assertSame($before[CacheGroup::PRODUCTS], $after[CacheGroup::PRODUCTS]);
    }

    public static function settingTypesWithExtraGroups(): array
    {
        return [
            'listing priority' => ['category_list_priority', [...CacheGroup::CATALOG_GROUPS, CacheGroup::PRODUCTS, CacheGroup::SHOPS]],
            'deal priority' => ['flash_deal_priority', [...CacheGroup::CATALOG_GROUPS, CacheGroup::PRODUCTS, CacheGroup::SHOPS, CacheGroup::PROMOTIONS]],
            'auction setting' => ['auction_commission_percentage', [CacheGroup::AUCTION]],
            'storage connection' => ['storage_connection_type', [...CacheGroup::CATALOG_GROUPS, CacheGroup::PRODUCTS, CacheGroup::SHOPS, CacheGroup::CONTENT, CacheGroup::PROMOTIONS, CacheGroup::WHOLESALE]],
            'company logo' => ['company_web_logo', [...CacheGroup::CATALOG_GROUPS, CacheGroup::PRODUCTS, CacheGroup::SHOPS, CacheGroup::CONTENT, CacheGroup::PROMOTIONS, CacheGroup::WHOLESALE]],
            'product visibility' => ['digital_product', [CacheGroup::PRODUCTS, CacheGroup::AUCTION]],
            'vendor mode' => ['business_mode', [CacheGroup::PRODUCTS, CacheGroup::AUCTION]],
            'in-house availability' => ['temporary_close', [CacheGroup::PRODUCTS, CacheGroup::SHOPS]],
        ];
    }

    #[DataProvider('settingTypesWithExtraGroups')]
    public function test_saving_a_setting_rotates_settings_and_the_groups_that_cache_data_derived_from_it(string $settingType, array $extraGroups): void
    {
        $before = $this->groupVersions();

        DB::transaction(function () use ($settingType): void {
            app(BusinessSettingService::class)->updateOrInsert(params: ['type' => $settingType], data: ['value' => '0']);
        });

        $after = $this->groupVersions();

        foreach ([CacheGroup::SETTINGS, ...$extraGroups] as $group) {
            $this->assertGreaterThan($before[$group], $after[$group], "{$settingType} must rotate [{$group}].");
        }

        foreach (array_diff([CacheGroup::PANEL, CacheGroup::REPORTS, CacheGroup::AI, CacheGroup::SHIPPING], $extraGroups) as $group) {
            $this->assertSame($before[$group], $after[$group], "{$settingType} must leave [{$group}] alone.");
        }
    }

    public function test_saving_a_cosmetic_setting_rotates_no_group_beyond_settings(): void
    {
        $before = $this->groupVersions();

        DB::transaction(function (): void {
            app(BusinessSettingService::class)->updateOrInsert(params: ['type' => 'primary_color'], data: ['value' => '#1455AE']);
        });

        $after = $this->groupVersions();

        foreach (array_diff(CacheGroup::ALL, [CacheGroup::SETTINGS]) as $group) {
            $this->assertSame($before[$group], $after[$group], "A cosmetic setting must leave [{$group}] alone.");
        }
    }

    public function test_placing_a_five_line_order_rotates_only_the_reports_group(): void
    {
        $orderId = (int) Order::query()->value('id');
        $productId = (int) Product::query()->value('id');
        $before = $this->groupVersions();

        for ($line = 1; $line <= 5; $line++) {
            app(OrderDetailService::class)->create(data: [
                'order_id' => $orderId,
                'product_id' => $productId,
                'qty' => $line,
                'price' => 10,
                'delivery_status' => 'pending',
                'payment_status' => 'unpaid',
            ]);
        }

        $after = $this->groupVersions();

        $this->assertGreaterThan($before[CacheGroup::REPORTS], $after[CacheGroup::REPORTS]);

        foreach (array_diff(CacheGroup::ALL, [CacheGroup::REPORTS]) as $group) {
            $this->assertSame($before[$group], $after[$group], "An order line must leave [{$group}] alone.");
        }
    }

    public function test_warm_home_command_is_no_longer_scheduled(): void
    {
        $commands = collect(app(Schedule::class)->events())->map(fn ($event): string => (string) $event->command);

        $this->assertFalse($commands->contains(fn (string $command): bool => str_contains($command, 'cache:warm-home')));
        $this->assertArrayNotHasKey('cache:warm-home', $this->app->make(Kernel::class)->all());
    }

    private function saveTenSettings(): void
    {
        $service = app(BusinessSettingService::class);

        foreach (range(1, 10) as $row) {
            $service->updateOrInsert(params: ['type' => 'narrow_invalidation_fixture_'.$row], data: ['value' => (string) $row]);
        }
    }

    private function groupVersions(): array
    {
        return $this->groupRotationCounts();
    }
}
