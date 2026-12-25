<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Models\Seller;
use App\Models\Shop;
use App\Services\Cache\AppCache;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Builder\app\Contracts\StorefrontScopeResolver;
use Modules\Builder\app\Models\BuilderSetup;
use Modules\Builder\app\Models\TenantDomainConfig;
use Modules\Builder\app\Services\BuilderSetupService;
use Tests\TestCase;

class BuilderScopeCacheTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        AppCache::forgetGroup(CacheGroup::SHOPS);
    }

    public function test_two_tenants_on_two_hosts_never_share_a_scope_key_or_payload(): void
    {
        $resolver = app(StorefrontScopeResolver::class);

        [, $shopA, $hostA] = $this->makeTenant('tenant-a');
        [, $shopB, $hostB] = $this->makeTenant('tenant-b');

        $scopeA = $resolver->resolveFromRequest($this->requestForHost($hostA));
        $scopeB = $resolver->resolveFromRequest($this->requestForHost($hostB));

        $this->assertNotNull($scopeA);
        $this->assertNotNull($scopeB);
        $this->assertSame($shopA->id, $scopeA->subTenantId);
        $this->assertSame($shopB->id, $scopeB->subTenantId);
        $this->assertNotSame($scopeA->subTenantId, $scopeB->subTenantId);
        $this->assertNotSame($scopeA->tenantId, $scopeB->tenantId);

        $scopeAAgain = $resolver->resolveFromRequest($this->requestForHost($hostA));
        $this->assertSame($shopA->id, $scopeAAgain->subTenantId);
    }

    public function test_a_warm_scope_resolves_without_reading_the_domain_table(): void
    {
        $resolver = app(StorefrontScopeResolver::class);

        [, $shop, $host] = $this->makeTenant('tenant-warm');

        $resolver->resolveFromRequest($this->requestForHost($host));

        DB::flushQueryLog();
        DB::enableQueryLog();

        $scope = $resolver->resolveFromRequest($this->requestForHost($host));

        $domainQueries = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'tenant_domain_configs'));
        DB::disableQueryLog();

        $this->assertSame($shop->id, $scope->subTenantId);
        $this->assertSame([], $domainQueries);
    }

    public function test_an_unknown_host_still_falls_back_to_the_shop_identifier(): void
    {
        $resolver = app(StorefrontScopeResolver::class);

        [, $shop] = $this->makeTenant('tenant-fallback');
        $unknownHost = 'unknown-'.uniqid().'.test';

        $resolver->resolveFromRequest(Request::create('http://'.$unknownHost.'/'));
        $scope = $resolver->resolveFromRequest(Request::create('http://'.$unknownHost.'/?shop_id='.$shop->id));

        $this->assertSame($shop->id, $scope?->subTenantId);
    }

    public function test_suspending_the_seller_removes_the_scope_on_the_next_request(): void
    {
        $resolver = app(StorefrontScopeResolver::class);

        [$seller, , $host] = $this->makeTenant('tenant-suspend');

        $scope = $resolver->resolveFromRequest($this->requestForHost($host));
        $this->assertNotNull($scope);

        $seller->update(['status' => 'suspended']);

        $scopeAfterSuspension = $resolver->resolveFromRequest($this->requestForHost($host));
        $this->assertNull($scopeAfterSuspension);
    }

    public function test_hiding_a_tenant_domain_config_removes_the_cached_scope_on_the_next_request(): void
    {
        $resolver = app(StorefrontScopeResolver::class);
        $service = app(BuilderSetupService::class);

        [$seller, $shop, $host] = $this->makeTenant('tenant-domain-refresh');

        $scope = $resolver->resolveFromRequest($this->requestForHost($host));
        $this->assertNotNull($scope);
        $this->assertSame($shop->name, $scope->displayName);

        $service->saveDraft('domain-settings', [
            'website_visibility' => false,
            'domains_list' => [['type' => 'custom', 'value' => $host]],
            'connected_domain' => $host,
        ], $seller->id, $shop->id);

        $scopeAfterHidden = $resolver->resolveFromRequest($this->requestForHost($host));
        $this->assertNull($scopeAfterHidden);
    }

    public function test_publishing_a_change_is_visible_next_request_while_a_saved_draft_is_not(): void
    {
        $service = app(BuilderSetupService::class);
        $group = 'home-page-setup';
        [$tenantId, $subTenantId] = $this->uniqueScopeIds();

        $service->saveDraft($group, ['hero_title' => 'Draft title'], $tenantId, $subTenantId);

        $published = $service->getCachedPublishedSettings($group, $tenantId, $subTenantId);
        $this->assertFalse($published->pluck('key')->contains('hero_title'));

        $service->publish($group, [], $tenantId, $subTenantId);

        $publishedAfter = $service->getCachedPublishedSettings($group, $tenantId, $subTenantId);
        $row = $publishedAfter->firstWhere('key', 'hero_title');
        $this->assertNotNull($row);
        $this->assertSame('Draft title', $row->decoded_value);

        $service->saveDraft($group, ['hero_title' => 'Second draft'], $tenantId, $subTenantId);

        $publishedWhileDraftPending = $service->getCachedPublishedSettings($group, $tenantId, $subTenantId);
        $this->assertSame('Draft title', $publishedWhileDraftPending->firstWhere('key', 'hero_title')->decoded_value);
    }

    public function test_discarding_a_draft_forgets_the_published_cache_key_safely(): void
    {
        $service = app(BuilderSetupService::class);
        $group = 'about-us-page-setup';
        [$tenantId, $subTenantId] = $this->uniqueScopeIds();

        $service->getCachedPublishedSettings($group, $tenantId, $subTenantId);
        $service->saveDraft($group, ['body' => 'Discard me'], $tenantId, $subTenantId);
        $service->discardDraft($group, $tenantId, $subTenantId);

        $published = $service->getCachedPublishedSettings($group, $tenantId, $subTenantId);
        $this->assertFalse($published->pluck('key')->contains('body'));
        $this->assertFalse($service->hasDraft($group, $tenantId, $subTenantId));
    }

    private function makeTenant(string $label): array
    {
        $seller = Seller::create([
            'f_name' => 'Cache',
            'l_name' => 'Wiring',
            'phone' => $this->uniquePhone(),
            'email' => $label.'-'.uniqid('', true).'@example.test',
            'password' => bcrypt('cache-wiring-secret'),
            'status' => 'approved',
        ]);

        $shop = Shop::create([
            'seller_id' => $seller->id,
            'name' => $label.'-shop-'.uniqid('', true),
            'slug' => $label.'-'.uniqid('', true),
            'address' => 'Cache wiring test address',
            'contact' => '0123456789',
            'banner' => 'default.png',
        ]);

        $host = strtolower($label).'-'.uniqid('', true).'.test';

        TenantDomainConfig::create([
            'tenant_id' => $seller->id,
            'sub_tenant_id' => $shop->id,
            'type' => 'custom-domain',
            'domain' => $host,
            'is_connected' => true,
            'is_primary' => true,
            'website_visibility' => true,
        ]);

        return [$seller, $shop, $host];
    }

    private function requestForHost(string $host): Request
    {
        return Request::create('http://'.$host.'/');
    }

    private function uniquePhone(): string
    {
        return (string) random_int(1000000000, 1999999999);
    }

    private function uniqueScopeIds(): array
    {
        $tenantId = random_int(900000, 949999);
        $subTenantId = random_int(950000, 999999);

        BuilderSetup::where('tenant_id', $tenantId)->where('sub_tenant_id', $subTenantId)->delete();

        return [$tenantId, $subTenantId];
    }
}
