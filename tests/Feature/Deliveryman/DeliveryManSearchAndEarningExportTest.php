<?php

namespace Tests\Feature\Deliveryman;

use App\Enums\ExportFileNames\Admin\DeliveryMan as DeliveryManExport;
use App\Exports\DeliveryManOrderHistory;
use App\Models\Admin;
use App\Models\DeliveryMan;
use App\Models\Order;
use App\Models\Seller;
use App\Services\New\DeliveryManService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class DeliveryManSearchAndEarningExportTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[Test]
    public function the_admin_rating_search_accepts_an_empty_value_and_lists_every_review(): void
    {
        $deliveryMan = $this->adminDeliveryMan();

        $unfiltered = $this->actingAsAdmin()->get(route('admin.people.delivery-man.rating', ['id' => $deliveryMan->id]))->assertOk();
        $emptySearch = $this->actingAsAdmin()->get(route('admin.people.delivery-man.rating', ['id' => $deliveryMan->id, 'searchValue' => '']))->assertOk();

        $this->assertSame($unfiltered->viewData('reviews')->total(), $emptySearch->viewData('reviews')->total());
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*name="searchValue"[^>]*required/s', $emptySearch->getContent());
    }

    #[Test]
    public function the_vendor_rating_search_input_is_not_required(): void
    {
        $deliveryMan = $this->requireFixture(DeliveryMan::query()->where('seller_id', '!=', DeliveryManService::SELLER_ADMIN)->orderBy('id')->first(), 'a vendor delivery man');
        $seller = $this->requireFixture(Seller::query()->find($deliveryMan->seller_id), 'the delivery man vendor');
        $this->applyHttpViewSettings();

        $response = $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.delivery-man.rating', ['id' => $deliveryMan->id, 'search' => '']))
            ->assertOk();

        $this->assertDoesNotMatchRegularExpression('/<input[^>]*name="search"[^>]*required/s', $response->getContent());
    }

    #[Test]
    public function the_earning_export_link_carries_the_search_and_the_export_applies_it(): void
    {
        $deliveryMan = $this->adminDeliveryMan(minimumOrders: 2);
        $searchValue = (string) Order::query()->where('delivery_man_id', $deliveryMan->id)->orderByDesc('id')->value('id');

        $page = $this->actingAsAdmin()
            ->get(route('admin.people.delivery-man.order-wise-earning', ['id' => $deliveryMan->id, 'searchValue' => $searchValue]))
            ->assertOk();

        $this->assertStringContainsString('searchValue='.$searchValue, html_entity_decode($page->getContent()));

        Excel::fake();

        $this->actingAsAdmin()
            ->get(route('admin.people.delivery-man.order-history-log-export', ['id' => $deliveryMan->id, 'type' => 'earn', 'searchValue' => $searchValue]))
            ->assertOk();

        Excel::assertDownloaded(DeliveryManExport::EXPORT_EARNING_LIST_XLSX, function (DeliveryManOrderHistory $export) use ($searchValue): bool {
            $data = $export->view()->getData()['data'];
            $exportedIds = collect($data['orders'])->pluck('id')->map(fn ($id): string => (string) $id);

            return $data['search'] === $searchValue
                && $exportedIds->contains($searchValue)
                && $exportedIds->every(fn (string $id): bool => str_contains($id, $searchValue));
        });
    }

    private function adminDeliveryMan(int $minimumOrders = 0): DeliveryMan
    {
        return $this->requireFixture(
            DeliveryMan::query()
                ->where('seller_id', DeliveryManService::SELLER_ADMIN)
                ->whereHas('orders', null, '>=', max($minimumOrders, 1))
                ->orderBy('id')
                ->first(),
            'an admin delivery man with orders',
        );
    }

    private function actingAsAdmin(): self
    {
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'a master admin');
        $this->applyHttpViewSettings();

        return $this->actingAs($admin, 'admin')->withSession(['local' => 'en']);
    }
}
