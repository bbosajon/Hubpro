<?php

namespace Tests\Feature\LoadTest;

use App\Console\Commands\LoadTestScenario;
use Database\Seeders\LoadTest\LoadTestManifest;
use Database\Seeders\LoadTest\Scenario\Builders\Builder;
use Database\Seeders\LoadTest\Scenario\BulkWriter;
use Database\Seeders\LoadTest\Scenario\Context;
use Database\Seeders\LoadTest\Scenario\ImagePool;
use Database\Seeders\LoadTest\Scenario\IntegrityCheck;
use Database\Seeders\LoadTest\Scenario\RandomSource;
use Database\Seeders\LoadTest\Scenario\Registry;
use Database\Seeders\LoadTest\Scenario\Timeline;
use Database\Seeders\LoadTest\Scenario\Volume;
use Database\Seeders\LoadTest\SchemaInspector;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class ScenarioMarketplaceTest extends TestCase
{
    use DatabaseTransactions;
    use PinsBusinessSettings;

    private const SMOKE_SCALE = 0.004;

    private LoadTestManifest $manifest;

    private Registry $registry;

    private array $tablesSeededBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->pinSellerwiseShipping();

        $schema = new SchemaInspector(connectionName: config('database.default'));
        $this->manifest = new LoadTestManifest(connectionName: config('database.default'), databaseName: $schema->databaseName());
        $this->tablesSeededBefore = $this->manifest->seededTables();
        $this->registry = new Registry(schema: $schema, manifest: $this->manifest);
        $this->registry->forgetStepMarkers();
        $random = new RandomSource(seed: 6);
        $writer = new BulkWriter(schema: $schema, manifest: $this->manifest);
        $context = new Context(
            volume: new Volume(scale: self::SMOKE_SCALE),
            random: $random,
            timeline: new Timeline(random: $random, now: time()),
            writer: $writer,
            registry: $this->registry,
            images: new ImagePool(random: $random),
            passwordHash: 'not-a-real-hash',
        );

        DB::statement('SET SESSION foreign_key_checks = 0');

        try {
            foreach (LoadTestScenario::BUILDER_CLASSES as $builderClass) {
                $builder = new $builderClass($context);
                assert($builder instanceof Builder);
                $builder->build();
                $writer->flushAll();
                $this->registry->reset();
            }
        } finally {
            DB::statement('SET SESSION foreign_key_checks = 1');
        }
    }

    protected function tearDown(): void
    {
        $this->registry->forgetStepMarkers();

        foreach (array_diff($this->manifest->seededTables(), $this->tablesSeededBefore) as $table) {
            $this->manifest->forget($table);
        }

        parent::tearDown();
    }

    public function test_generated_marketplace_passes_every_integrity_check(): void
    {
        $violations = array_filter((new IntegrityCheck(registry: $this->registry))->run());

        $this->assertSame([], $violations);
    }

    public function test_every_business_module_and_addon_area_receives_rows(): void
    {
        foreach (['users', 'sellers', 'categories', 'brands', 'products', 'products_wholesale', 'orders', 'order_details', 'order_status_histories', 'reviews', 'wishlists', 'auction_products', 'auction_bids', 'campaign_shops', 'courier_shipments', 'ai_chat_messages', 'blogs'] as $table) {
            $this->assertGreaterThan(0, $this->registry->generatedCount($table), $table);
        }

        $this->assertGreaterThan(0, DB::table('orders')->where('id', '>', $this->registry->baseline('orders'))->where('business_module', 'wholesale')->count());
    }

    public function test_admin_vendor_customer_and_module_side_tables_receive_rows(): void
    {
        foreach (['order_details_rewards', 'order_edit_histories', 'deliveryman_notifications', 'products_wholesale_attribute_images', 'banners', 'most_demandeds', 'emergency_contacts', 'subscriptions', 'contacts', 'vendor_cash_collections', 'courier_provider_addresses', 'auction_wallets', 'auction_wallet_transactions'] as $table) {
            $this->assertGreaterThan(0, $this->registry->generatedCount($table), $table);
        }
    }

    public function test_auction_wallet_balances_match_their_last_transaction(): void
    {
        $mismatched = DB::table('auction_wallets')
            ->where('auction_wallets.id', '>', $this->registry->baseline('auction_wallets'))
            ->whereRaw('auction_wallets.withdrawable_balance <> (SELECT t.withdrawable_balance_after FROM auction_wallet_transactions t WHERE t.auction_wallet_id = auction_wallets.id ORDER BY t.id DESC LIMIT 1)')
            ->count();

        $this->assertSame(0, $mismatched);
    }

    public function test_products_are_translated_into_every_active_non_default_locale(): void
    {
        $locales = DB::table('translations')
            ->where('translationable_type', 'App\Models\Product')
            ->where('id', '>', $this->registry->baseline('translations'))
            ->distinct()
            ->pluck('locale')
            ->sort()
            ->values()
            ->all();

        $this->assertSame(['ar', 'bn', 'hi'], $locales);
    }

    public function test_order_lines_belong_to_the_seller_of_their_order(): void
    {
        $mismatched = DB::table('order_details')
            ->join('orders', 'orders.id', '=', 'order_details.order_id')
            ->where('order_details.id', '>', $this->registry->baseline('order_details'))
            ->whereColumn('order_details.seller_id', '<>', 'orders.seller_id')
            ->count();

        $this->assertSame(0, $mismatched);
    }
}
