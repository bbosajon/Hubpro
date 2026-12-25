<?php

namespace Tests\Feature\Chat;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class CustomerApiSupportTicketAttachmentTest extends ContractTestCase
{
    use SeedsMobileAuth;

    #[Test]
    public function a_document_attached_to_a_new_ticket_and_to_a_reply_is_stored(): void
    {
        Storage::fake('public');
        $customerId = $this->actingAsApiCustomer();

        $created = $this->post($this->url('api/v6/customer/support-tickets'), [
            'subject' => 'Damaged parcel',
            'type' => 'Delivery',
            'description' => 'The box arrived crushed',
            'file' => [UploadedFile::fake()->create('invoice.pdf', 40, 'application/pdf')],
        ], ['Accept' => 'application/json', 'lang' => 'en'])->assertCreated();

        $ticketId = (int) $created->json('content.data.id');
        $this->assertSame($customerId, (int) DB::table('support_tickets')->where('id', $ticketId)->value('customer_id'));
        $this->assertCount(1, (array) json_decode((string) DB::table('support_tickets')->where('id', $ticketId)->value('attachment'), true));

        $this->post($this->url("api/v6/customer/support-tickets/{$ticketId}/conversations"), [
            'message' => 'Here is the courier receipt',
            'file' => [UploadedFile::fake()->create('receipt.pdf', 40, 'application/pdf')],
        ], ['Accept' => 'application/json', 'lang' => 'en'])->assertSuccessful();

        $replyAttachment = DB::table('support_ticket_convs')->where('support_ticket_id', $ticketId)->latest('id')->value('attachment');
        $this->assertCount(1, (array) json_decode((string) $replyAttachment, true));
    }
}
