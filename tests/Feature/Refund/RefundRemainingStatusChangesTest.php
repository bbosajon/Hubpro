<?php

namespace Tests\Feature\Refund;

use App\Models\RefundRequest;
use App\Services\New\RefundRequestService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class RefundRemainingStatusChangesTest extends TestCase
{
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_a_once_approved_refund_has_one_approval_and_every_rejection_left(): void
    {
        $refund = (new RefundRequest)->forceFill(['approved_count' => 1, 'denied_count' => 0]);

        $this->assertSame(
            [RefundRequestService::STATUS_APPROVED => 1, RefundRequestService::STATUS_REJECTED => RefundRequestService::STATUS_CHANGE_LIMIT],
            app(RefundRequestService::class)->getRemainingStatusChanges(refund: $refund),
        );
    }

    public function test_a_refund_past_the_limit_never_reports_a_negative_count(): void
    {
        $refund = (new RefundRequest)->forceFill(['approved_count' => 5, 'denied_count' => 2]);

        $this->assertSame(
            [RefundRequestService::STATUS_APPROVED => 0, RefundRequestService::STATUS_REJECTED => 0],
            app(RefundRequestService::class)->getRemainingStatusChanges(refund: $refund),
        );
    }
}
