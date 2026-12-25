<?php

namespace Tests\Feature\Refund;

use App\Models\Admin;
use App\Models\RefundRequest;
use App\Models\Seller;
use App\Services\New\RefundRequestService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class RefundStatusNoteMessageTest extends TestCase
{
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
    public function the_admin_refund_modals_name_the_note_by_its_label_when_it_is_left_empty(): void
    {
        $refundId = $this->refundWithoutNotes();
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'a master admin');
        $this->actingAs($admin, 'admin')->withSession(['local' => 'en']);

        $this->postJson(route('admin.retail.refund-section.refund.refund-status-update'), ['id' => $refundId, 'refund_status' => RefundRequestService::STATUS_APPROVED])
            ->assertStatus(422)
            ->assertJsonFragment(['error_code' => 'approved_note', 'message' => 'The approval note field is required']);

        $this->postJson(route('admin.retail.refund-section.refund.refund-status-update'), ['id' => $refundId, 'refund_status' => RefundRequestService::STATUS_REJECTED])
            ->assertStatus(422)
            ->assertJsonFragment(['error_code' => 'rejected_note', 'message' => 'The rejection note field is required']);
    }

    #[Test]
    public function the_vendor_refund_modals_name_the_note_by_its_label_when_it_is_left_empty(): void
    {
        $refundId = $this->refundWithoutNotes();
        $seller = $this->requireFixture(Seller::query()->where('status', 'approved')->orderBy('id')->first(), 'an approved vendor');
        $this->actingAs($seller, 'seller')->withSession(['local' => 'en']);

        $this->postJson(route('vendor.retail.refund.update-status'), ['id' => $refundId, 'refund_status' => RefundRequestService::STATUS_APPROVED])
            ->assertStatus(422)
            ->assertJsonFragment(['error_code' => 'approved_note', 'message' => 'The approval note field is required']);

        $this->postJson(route('vendor.retail.refund.update-status'), ['id' => $refundId, 'refund_status' => RefundRequestService::STATUS_REJECTED])
            ->assertStatus(422)
            ->assertJsonFragment(['error_code' => 'rejected_note', 'message' => 'The rejection note field is required']);
    }

    private function refundWithoutNotes(): int
    {
        $refund = $this->requireFixture(RefundRequest::query()->orderBy('id')->first(), 'a refund request');
        $refund->update(['status' => RefundRequestService::STATUS_PENDING, 'approved_note' => null, 'rejected_note' => null]);

        return (int) $refund->id;
    }
}
