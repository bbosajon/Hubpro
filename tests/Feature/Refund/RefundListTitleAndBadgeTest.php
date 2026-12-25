<?php

namespace Tests\Feature\Refund;

use App\Models\Admin;
use App\Models\RefundRequest;
use App\Models\Seller;
use App\Services\New\RefundRequestService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class RefundListTitleAndBadgeTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const TITLES = [
        RefundRequestService::STATUS_PENDING => 'Pending Refund Requests List',
        RefundRequestService::STATUS_APPROVED => 'Approved Refund Requests List',
        RefundRequestService::STATUS_REFUNDED => 'Refunded Refund Requests List',
        RefundRequestService::STATUS_REJECTED => 'Rejected Refund Requests List',
    ];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[Test]
    public function each_admin_refund_tab_is_titled_for_its_status_and_its_badge_matches_the_list(): void
    {
        foreach (self::TITLES as $status => $title) {
            $response = $this->getAdminList(status: $status);

            $response->assertSeeText($title);
            $this->assertSame(
                $response->viewData('refundList')->total(),
                app(RefundRequestService::class)->getCachedPanelBadgeCounts()[$status] ?? 0,
                $status.' badge differs from its list',
            );

            foreach (array_diff_key(self::TITLES, [$status => true]) as $otherTitle) {
                $response->assertDontSeeText($otherTitle);
            }
        }
    }

    #[Test]
    public function moving_a_rejected_refund_to_approved_updates_the_rejected_badge_on_the_next_page_view(): void
    {
        $refund = $this->requireFixture(
            RefundRequest::query()->where('status', RefundRequestService::STATUS_REJECTED)->whereHas('order', fn ($order) => $order->where('business_module', 'retail'))->first(),
            'a rejected retail refund request',
        );

        $this->getAdminList(status: RefundRequestService::STATUS_REJECTED);

        app(RefundRequestService::class)->updateStatusByAdmin(
            refund: $refund,
            status: RefundRequestService::STATUS_APPROVED,
            approvedNote: 'Approved after review',
            rejectedNote: null,
            paymentInfo: null,
        );

        $response = $this->getAdminList(status: RefundRequestService::STATUS_REJECTED);

        $this->assertSame(
            $response->viewData('refundList')->total(),
            app(RefundRequestService::class)->getCachedPanelBadgeCounts()[RefundRequestService::STATUS_REJECTED] ?? 0,
        );
    }

    #[Test]
    public function each_vendor_refund_tab_is_titled_for_its_status(): void
    {
        $seller = $this->requireFixture(Seller::query()->where('status', 'approved')->orderBy('id')->first(), 'an approved vendor');
        $this->applyHttpViewSettings();

        foreach (self::TITLES as $status => $title) {
            $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])
                ->get(route('vendor.retail.refund.index', ['status' => $status]))
                ->assertOk()
                ->assertSeeText($title);
        }
    }

    private function getAdminList(string $status): TestResponse
    {
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'a master admin');
        $this->applyHttpViewSettings();

        return $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.retail.refund-section.refund.list', ['status' => $status]))
            ->assertOk();
    }
}
