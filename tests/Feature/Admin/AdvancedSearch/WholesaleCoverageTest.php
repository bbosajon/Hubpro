<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\Product;
use App\Models\Review;
use App\Models\Seller;
use App\Models\ShippingMethod;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Wholesale\app\Enums\CampaignShopStatus;
use Modules\Wholesale\app\Models\CampaignShop;
use Modules\Wholesale\app\Models\ProductFaq;
use Modules\Wholesale\app\Services\Product\FaqService;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use Modules\Wholesale\app\Services\Shipping\ShippingMethodService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\IndexesAdvancedSearchRecords;
use Tests\Feature\Wholesale\Concerns\InteractsWithWholesaleAddon;
use Tests\TestCase;

class WholesaleCoverageTest extends TestCase
{
    use DatabaseTransactions;
    use IndexesAdvancedSearchRecords;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleAddon;

    private const PROBE = 'Zqxwholesalecoverageprobe';

    private const TRANSLATED_PROBE = 'زقكستغطيةالجملة';

    private const TRANSLATION_LOCALE = 'sa';

    private const ENGLISH_SESSION = ['local' => 'en'];

    private const SUPER_ADMIN_ID = 1;

    private const IN_HOUSE_SELLER_ID = 1;

    private const FAQ_TYPE = 'wholesale_product_faqs';

    private const FAQ_RESULT_TYPE = 'product_faqs';

    private const REVIEW_RESULT_TYPE = 'reviews';

    private const SHIPPING_RESULT_TYPE = 'shipping_methods';

    private const PARTICIPANT_TYPE = 'wholesale_campaign_participants';

    private const PARTICIPANT_RESULT_TYPE = 'campaign_participants';

    private const INACTIVE_STATUS = 0;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->skipUnlessWholesaleAddonPublished();

        Cache::flush();
        RequestMemo::flush();

        config(['search.driver' => 'like']);
    }

    public function test_admin_and_the_owning_vendor_find_a_product_faq_by_its_question_and_its_translated_question(): void
    {
        [$owner, $otherVendor] = $this->approvedSellers(count: 2);
        [$ownProduct, $foreignProduct] = $this->wholesaleProducts(count: 2);
        $this->moveProductTo(product: $ownProduct, seller: $owner);
        $this->moveProductTo(product: $foreignProduct, seller: $otherVendor);
        $this->replaceFaqs(product: $ownProduct, label: 'own');
        $this->replaceFaqs(product: $foreignProduct, label: 'foreign');

        $ownFaqUri = $this->faqReviewUri(panel: 'admin', product: $ownProduct, question: self::PROBE.' own question');
        $foreignFaqUri = $this->faqReviewUri(panel: 'admin', product: $foreignProduct, question: self::PROBE.' foreign question');

        $adminUris = $this->uris(response: $this->adminSearch(keyword: self::PROBE.' own'), type: self::FAQ_RESULT_TYPE);
        $translatedAdminUris = $this->uris(response: $this->adminSearch(keyword: self::TRANSLATED_PROBE), type: self::FAQ_RESULT_TYPE);

        $this->assertContains($ownFaqUri, $adminUris);
        $this->assertContains($ownFaqUri, $translatedAdminUris);
        $this->assertContains($foreignFaqUri, $translatedAdminUris);

        $vendorUris = $this->uris(response: $this->vendorSearch(seller: $owner, keyword: self::PROBE), type: self::FAQ_RESULT_TYPE);
        $translatedVendorUris = $this->uris(response: $this->vendorSearch(seller: $owner, keyword: self::TRANSLATED_PROBE), type: self::FAQ_RESULT_TYPE);
        $vendorFaqUri = $this->faqReviewUri(panel: 'vendor', product: $ownProduct, question: self::PROBE.' own question');

        $this->assertSame([$vendorFaqUri], $vendorUris);
        $this->assertSame([$vendorFaqUri], $translatedVendorUris);
    }

    public function test_a_faq_is_indexed_as_wholesale_with_the_product_owner_and_follows_a_renamed_or_moved_product(): void
    {
        [$owner, $otherVendor] = $this->approvedSellers(count: 2);
        [$product] = $this->wholesaleProducts(count: 1);
        $this->moveProductTo(product: $product, seller: $owner);
        $faq = $this->replaceFaqs(product: $product, label: 'moving')->first();

        $record = $this->indexRecord(type: self::FAQ_TYPE, id: $faq->id);
        $this->assertSame(BusinessModule::WHOLESALE, $record->business_module);
        $this->assertSame($owner->id, (int) $record->seller_id);

        $product->update(['name' => self::PROBE.' renamed product', 'user_id' => $otherVendor->id]);

        $record = $this->indexRecord(type: self::FAQ_TYPE, id: $faq->id);
        $this->assertStringContainsString(Str::lower(self::PROBE.' renamed product'), $record->search_text);
        $this->assertSame($otherVendor->id, (int) $record->seller_id);
        $this->assertSame([], $this->uris(response: $this->vendorSearch(seller: $owner, keyword: self::PROBE), type: self::FAQ_RESULT_TYPE));
        $this->assertSame(
            [$this->faqReviewUri(panel: 'vendor', product: $product, question: self::PROBE.' moving question')],
            $this->uris(response: $this->vendorSearch(seller: $otherVendor, keyword: self::PROBE), type: self::FAQ_RESULT_TYPE),
        );
    }

    public function test_replacing_the_faqs_of_a_product_drops_the_index_rows_of_the_removed_ones(): void
    {
        [$product] = $this->wholesaleProducts(count: 1);
        $removedFaq = $this->replaceFaqs(product: $product, label: 'removed')->first();

        $this->assertNotNull($this->indexRecord(type: self::FAQ_TYPE, id: $removedFaq->id));

        $keptFaq = $this->replaceFaqs(product: $product, label: 'kept')->first();

        $this->assertNull($this->indexRecord(type: self::FAQ_TYPE, id: $removedFaq->id));
        $this->assertNotNull($this->indexRecord(type: self::FAQ_TYPE, id: $keptFaq->id));
    }

    public function test_the_faq_list_matches_wildcards_literally_and_filters_by_the_product_owner(): void
    {
        [$owner, $otherVendor] = $this->approvedSellers(count: 2);
        [$product] = $this->wholesaleProducts(count: 1);
        $this->moveProductTo(product: $product, seller: $owner);
        $faq = ProductFaq::query()->create([
            'product_id' => $product->id,
            'question' => self::PROBE.' 100% sealed',
            'answer' => self::PROBE.' answer',
            'priority' => 1,
            'status' => 1,
        ]);
        $faqService = app(FaqService::class);

        $this->assertSame([$faq->id], $faqService->getList(searchValue: '100%', dataLimit: 'all', filters: ['product_id' => $product->id])->pluck('id')->all());
        $this->assertSame([], $faqService->getList(searchValue: self::PROBE.'_', dataLimit: 'all', filters: ['product_id' => $product->id])->pluck('id')->all());
        $this->assertSame([$faq->id], $faqService->getList(dataLimit: 'all', filters: ['id' => [$faq->id], FaqService::FILTER_PRODUCT_SELLER_ID => $owner->id])->pluck('id')->all());
        $this->assertSame([], $faqService->getList(dataLimit: 'all', filters: ['id' => [$faq->id], FaqService::FILTER_PRODUCT_SELLER_ID => $otherVendor->id])->pluck('id')->all());
    }

    public function test_admin_finds_inactive_wholesale_reviews_and_an_employee_without_the_customer_permission_does_not(): void
    {
        [$product] = $this->wholesaleProducts(count: 1);
        $this->renameProduct(product: $product, name: self::PROBE.' reviewed product');
        $reviewId = $this->createReview(product: $product, status: self::INACTIVE_STATUS);
        $reviewListUri = $this->relativeRoute(name: 'admin.people.reviews.list', parameters: ['business_module' => BusinessModule::WHOLESALE, 'product_id' => $product->id]);

        $this->assertSame(BusinessModule::WHOLESALE, $this->indexRecord(type: 'reviews', id: $reviewId)->business_module);
        $this->assertContains($reviewListUri, $this->uris(response: $this->adminSearch(keyword: self::PROBE), type: self::REVIEW_RESULT_TYPE));

        $employee = $this->employeeHolding(permissions: ['wholesale.dashboard', 'wholesale.catalog']);

        $this->assertNotContains($reviewListUri, $this->uris(response: $this->adminSearch(keyword: self::PROBE, admin: $employee), type: self::REVIEW_RESULT_TYPE));
    }

    public function test_a_vendor_finds_its_own_wholesale_shipping_method_labelled_wholesale_and_never_another_vendors(): void
    {
        [$owner, $otherVendor] = $this->approvedSellers(count: 2);
        $ownMethodId = $this->createShippingMethod(seller: $owner, context: BusinessModule::WHOLESALE);
        $retailMethodId = $this->createShippingMethod(seller: $owner, context: BusinessModule::RETAIL);
        $foreignMethodId = $this->createShippingMethod(seller: $otherVendor, context: BusinessModule::WHOLESALE);

        $items = $this->resultItems(response: $this->vendorSearch(seller: $owner, keyword: self::PROBE))->where('type', self::SHIPPING_RESULT_TYPE);
        $uris = $items->pluck('uri')->all();
        $wholesaleUri = $this->relativeRoute(name: 'vendor.wholesale.shipping-method.update', parameters: ['id' => $ownMethodId]);
        $retailUri = $this->relativeRoute(name: 'vendor.business-settings.shipping-method.update', parameters: ['id' => $retailMethodId]);

        $this->assertEqualsCanonicalizing([$wholesaleUri, $retailUri], $uris);
        $this->assertNotContains($this->relativeRoute(name: 'vendor.wholesale.shipping-method.update', parameters: ['id' => $foreignMethodId]), $uris);
        $this->assertSame(BusinessModule::WHOLESALE, $items->firstWhere('uri', $wholesaleUri)['business_module']);
        $this->assertSame(BusinessModule::RETAIL, $items->firstWhere('uri', $retailUri)['business_module']);
        $this->assertSame(BusinessModule::WHOLESALE, $this->indexRecord(type: 'shipping_methods', id: $ownMethodId)->business_module);
    }

    public function test_campaign_participants_are_indexed_with_their_vendor_and_still_found_by_the_admin(): void
    {
        [$owner] = $this->approvedSellers(count: 1);
        $campaignId = $this->createCampaign();
        $participant = CampaignShop::query()->create([
            'campaign_id' => $campaignId,
            'seller_id' => $owner->id,
            'status' => CampaignShopStatus::APPROVED,
            'is_active' => true,
            'joined_at' => now(),
        ]);

        $record = $this->indexRecord(type: self::PARTICIPANT_TYPE, id: $participant->id);
        $this->assertSame(BusinessModule::WHOLESALE, $record->business_module);
        $this->assertSame($owner->id, (int) $record->seller_id);

        $shopName = (string) $participant->load('shop')->shop?->name;
        $participantUri = $this->relativeRoute(name: 'admin.wholesale.campaign.details', parameters: ['id' => $campaignId, 'searchValue' => $shopName]);

        $this->assertContains($participantUri, $this->uris(response: $this->adminSearch(keyword: self::PROBE.' campaign'), type: self::PARTICIPANT_RESULT_TYPE));
    }

    private function adminSearch(string $keyword, ?Admin $admin = null): TestResponse
    {
        return $this->actingAs($admin ?? Admin::query()->findOrFail(self::SUPER_ADMIN_ID), 'admin')
            ->withSession(self::ENGLISH_SESSION)
            ->getJson(route('admin.v2.advanced-search', ['keyword' => $keyword, 'business_module' => BusinessModule::WHOLESALE]))
            ->assertOk();
    }

    private function vendorSearch(Seller $seller, string $keyword): TestResponse
    {
        return $this->actingAs($seller, 'seller')
            ->withSession(self::ENGLISH_SESSION)
            ->getJson(route('vendor.advanced-search', ['keyword' => $keyword, 'business_module' => BusinessModule::WHOLESALE]))
            ->assertOk();
    }

    private function resultItems(TestResponse $response): Collection
    {
        return collect($response->json('result'))->flatten(depth: 1);
    }

    private function uris(TestResponse $response, string $type): array
    {
        return $this->resultItems(response: $response)->where('type', $type)->pluck('uri')->values()->all();
    }

    private function relativeRoute(string $name, array $parameters = []): string
    {
        return ltrim(route($name, $parameters, false), '/');
    }

    private function faqReviewUri(string $panel, Product $product, string $question): string
    {
        return $this->relativeRoute(name: $panel.'.wholesale.products.view.faq-review', parameters: ['id' => $product->id, 'searchValue' => $question]);
    }

    private function indexRecord(string $type, int $id): ?object
    {
        return DB::table('advanced_search_records')->where('record_type', $type)->where('record_id', $id)->first();
    }

    private function replaceFaqs(Product $product, string $label): Collection
    {
        return app(FaqService::class)->replaceProductFaqs(productId: $product->id, faqs: [[
            'lang' => [getSystemDefaultLanguage(), self::TRANSLATION_LOCALE],
            'question' => [self::PROBE.' '.$label.' question', self::TRANSLATED_PROBE.' '.$label],
            'answer' => [self::PROBE.' '.$label.' answer', self::TRANSLATED_PROBE],
            'priority' => 1,
            'status' => 1,
        ]]);
    }

    private function wholesaleProducts(int $count): array
    {
        $products = Product::query()
            ->withoutGlobalScopes()
            ->where('business_module', BusinessModule::WHOLESALE)
            ->orderBy('id')
            ->limit($count)
            ->get()
            ->all();

        if (count($products) < $count) {
            $this->markTestSkipped('Test database has fewer than '.$count.' wholesale products.');
        }

        foreach ($products as $product) {
            $this->renameProduct(product: $product, name: self::PROBE.' product '.$product->id);
        }

        return $products;
    }

    private function renameProduct(Product $product, string $name): void
    {
        DB::table('translations')
            ->where('translationable_type', Product::class)
            ->where('translationable_id', $product->id)
            ->where('key', 'name')
            ->delete();

        $product->update(['name' => $name]);
    }

    private function moveProductTo(Product $product, Seller $seller): void
    {
        $product->update(['added_by' => ProductWholesaleService::ADDED_BY_SELLER, 'user_id' => $seller->id]);
    }

    private function approvedSellers(int $count): array
    {
        $sellers = Seller::query()
            ->where('status', 'approved')
            ->where('id', '!=', self::IN_HOUSE_SELLER_ID)
            ->whereHas('shops', fn ($shops) => $shops->where('author_type', 'vendor'))
            ->orderBy('id')
            ->limit($count)
            ->get()
            ->all();

        if (count($sellers) < $count) {
            $this->markTestSkipped('Test database has fewer than '.$count.' approved sellers with a vendor shop.');
        }

        return $sellers;
    }

    private function createReview(Product $product, int $status): int
    {
        $customerId = (int) $this->requireFixture(DB::table('users')->where('id', '>', 0)->value('id'), 'customer');
        $reviewId = DB::table('reviews')->insertGetId([
            'product_id' => $product->id,
            'customer_id' => $customerId,
            'comment' => self::PROBE.' review',
            'rating' => 4,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->indexAdvancedSearchRecord(modelClass: Review::class, id: $reviewId);

        return $reviewId;
    }

    private function createShippingMethod(Seller $seller, string $context): int
    {
        $id = DB::table('shipping_methods')->insertGetId([
            'creator_id' => $seller->id,
            'creator_type' => ShippingMethodService::CREATOR_SELLER,
            'title' => self::PROBE.' '.$context.' shipping '.$seller->id,
            'cost' => 5,
            'duration' => '2 days',
            'status' => 1,
            'context' => $context,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->indexAdvancedSearchRecord(modelClass: ShippingMethod::class, id: $id);

        return $id;
    }

    private function createCampaign(): int
    {
        return DB::table('campaigns')->insertGetId([
            'business_module' => BusinessModule::WHOLESALE,
            'title' => self::PROBE.' campaign',
            'slug' => Str::slug(self::PROBE).'-'.uniqid(),
            'description' => self::PROBE,
            'min_discount' => 5,
            'max_discount' => 20,
            'start_date' => now()->subDay(),
            'end_date' => now()->addMonth(),
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function employeeHolding(array $permissions): Admin
    {
        $roleId = DB::table('admin_roles')->insertGetId([
            'name' => 'Wholesale coverage probe role',
            'module_access' => json_encode($permissions),
            'status' => 1,
        ]);

        $employeeId = DB::table('admins')->insertGetId([
            'name' => 'Wholesale coverage probe employee',
            'email' => 'wholesale-coverage-probe-'.Str::lower(Str::random(8)).'@example.test',
            'password' => bcrypt('wholesale-coverage-probe'),
            'admin_role_id' => $roleId,
            'status' => 1,
        ]);

        return Admin::query()->findOrFail($employeeId)->load('role');
    }
}
