<?php

namespace Tests\Feature\Chatting;

use App\Models\Admin;
use App\Services\New\SupportTicket\SupportTicketConvService;
use App\Services\New\SupportTicket\SupportTicketService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class AdminSupportTicketReplyTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
    }

    public function test_a_reply_is_saved_and_opens_the_ticket(): void
    {
        $ticketId = $this->createTicket();

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.support-ticket.replay', ['id' => $ticketId]), ['replay' => 'We are on it'])
            ->assertRedirect();

        $this->assertDatabaseHas('support_ticket_convs', ['support_ticket_id' => $ticketId, 'admin_message' => 'We are on it']);
        $this->assertSame(SupportTicketService::STATUS_OPEN, DB::table('support_tickets')->where('id', $ticketId)->value('status'));
    }

    public function test_a_failed_status_write_leaves_no_reply_behind(): void
    {
        $ticketId = $this->createTicket();

        $this->partialMock(SupportTicketService::class, function ($mock): void {
            $mock->shouldReceive('update')->andThrow(new RuntimeException('status write failed'));
        });

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.support-ticket.replay', ['id' => $ticketId]), ['replay' => 'Lost reply'])
            ->assertServerError();

        $this->assertDatabaseMissing('support_ticket_convs', ['support_ticket_id' => $ticketId]);
        $this->assertSame(SupportTicketService::STATUS_PENDING, DB::table('support_tickets')->where('id', $ticketId)->value('status'));
    }

    public function test_a_reply_longer_than_the_limit_is_refused_with_the_limit_in_the_message(): void
    {
        $ticketId = $this->createTicket();
        $limit = SupportTicketConvService::ADMIN_MESSAGE_MAX_LENGTH;

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.support-ticket.replay', ['id' => $ticketId]), ['replay' => str_repeat('a', $limit + 1)])
            ->assertRedirect()
            ->assertSessionHasErrors(['replay' => translate('You cannot send text longer than :count characters', ['count' => $limit])]);

        $this->assertStringContainsString((string) $limit, translate('You cannot send text longer than :count characters', ['count' => $limit]));
        $this->assertDatabaseMissing('support_ticket_convs', ['support_ticket_id' => $ticketId]);
    }

    public function test_a_reply_of_exactly_the_limit_is_saved(): void
    {
        $ticketId = $this->createTicket();
        $message = str_repeat('b', SupportTicketConvService::ADMIN_MESSAGE_MAX_LENGTH);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.support-ticket.replay', ['id' => $ticketId]), ['replay' => $message])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('support_ticket_convs', ['support_ticket_id' => $ticketId, 'admin_message' => $message]);
    }

    public function test_a_reply_to_a_missing_ticket_writes_nothing(): void
    {
        $missingId = (int) DB::table('support_tickets')->max('id') + 1000;

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.support-ticket.replay', ['id' => $missingId]), ['replay' => 'Nobody home'])
            ->assertRedirect(route('admin.people.support-ticket.view'));

        $this->assertDatabaseMissing('support_ticket_convs', ['support_ticket_id' => $missingId]);
    }

    private function createTicket(): int
    {
        return DB::table('support_tickets')->insertGetId([
            'customer_id' => (int) DB::table('users')->where('id', '>', 0)->orderBy('id')->value('id'),
            'subject' => 'Reply test '.Str::random(6),
            'type' => 'website_problem',
            'priority' => SupportTicketService::PRIORITY_LOW,
            'description' => 'Something is off',
            'status' => SupportTicketService::STATUS_PENDING,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
    }
}
