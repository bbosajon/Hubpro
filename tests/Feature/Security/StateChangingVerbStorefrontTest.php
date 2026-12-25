<?php

namespace Tests\Feature\Security;

use App\Models\ShippingAddress;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class StateChangingVerbStorefrontTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ROUTE_NAMES = [
        'account-delete',
        'support-ticket.delete',
        'support-ticket.close',
        'address-delete',
        'user-restock-request-delete',
        'customer.auth.logout',
        'cart.remove-all',
        'coupon.remove',
        'order-cancel',
    ];

    private User $owner;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->owner = User::query()->forceCreate([
            'name' => 'Verb Test',
            'f_name' => 'Verb',
            'l_name' => 'Test',
            'email' => Str::random(12).'@example.test',
            'phone' => '+1'.random_int(2000000000, 9999999999),
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
        ]);
    }

    private function createAddress(): ShippingAddress
    {
        return ShippingAddress::query()->create([
            'customer_id' => $this->owner->id,
            'is_guest' => false,
            'contact_person_name' => 'Verb Test',
            'address_type' => 'home',
            'address' => 'Street 1',
            'city' => 'City',
            'zip' => '1000',
            'phone' => '+10000000000',
            'country' => 'US',
        ]);
    }

    private function createTicket(): SupportTicket
    {
        return SupportTicket::query()->create([
            'customer_id' => $this->owner->id,
            'subject' => 'Verb test',
            'type' => 'Website problem',
            'priority' => 'Low',
            'description' => 'Verb test',
            'status' => 'open',
        ]);
    }

    public static function routeVerbs(): array
    {
        return collect(self::ROUTE_NAMES)->mapWithKeys(fn (string $name) => [$name => [$name]])->all();
    }

    #[DataProvider('routeVerbs')]
    public function test_the_route_no_longer_answers_get_and_is_post_only(string $name): void
    {
        $route = Route::getRoutes()->getByName($name);

        $this->assertNotNull($route);
        $this->assertSame(['POST'], $route->methods());
    }

    public function test_old_get_urls_return_405_and_change_nothing(): void
    {
        $address = $this->createAddress();
        $ticket = $this->createTicket();

        $this->actingAs($this->owner, 'customer');

        $this->get('customer/address/delete?id='.$address->id)->assertStatus(405);
        $this->get('customer/tickets/delete/'.$ticket->id)->assertStatus(405);
        $this->get('customer/tickets/close/'.$ticket->id)->assertStatus(405);
        $this->get('customer/profile/delete/'.$this->owner->id)->assertStatus(405);
        $this->get('customer/restock-requests/delete')->assertStatus(405);
        $this->get('customer/auth/logout')->assertStatus(405);
        $this->get('cart/remove-all')->assertStatus(405);
        $this->get('coupon/remove')->assertStatus(405);

        $this->assertNotNull(ShippingAddress::query()->find($address->id));
        $this->assertSame('open', SupportTicket::query()->find($ticket->id)->status);
        $this->assertNotNull(User::query()->find($this->owner->id));
        $this->assertAuthenticatedAs($this->owner, 'customer');
    }

    public function test_owner_can_delete_an_address_with_post(): void
    {
        $address = $this->createAddress();

        $this->actingAs($this->owner, 'customer')
            ->post('customer/address/delete', ['id' => $address->id])
            ->assertRedirect();

        $this->assertNull(ShippingAddress::query()->find($address->id));
    }

    public function test_owner_can_close_and_delete_a_ticket_with_post(): void
    {
        $closing = $this->createTicket();
        $deleting = $this->createTicket();

        $this->actingAs($this->owner, 'customer');

        $this->post('customer/tickets/close/'.$closing->id)->assertRedirect();
        $this->post('customer/tickets/delete/'.$deleting->id)->assertRedirect();

        $this->assertNotSame('open', SupportTicket::query()->find($closing->id)->status);
        $this->assertNull(SupportTicket::query()->find($deleting->id));
    }

    public function test_another_customer_cannot_touch_the_ticket_or_address_with_post(): void
    {
        $address = $this->createAddress();
        $ticket = $this->createTicket();
        $other = User::query()->forceCreate([
            'name' => 'Other',
            'f_name' => 'Other',
            'l_name' => 'User',
            'email' => Str::random(12).'@example.test',
            'phone' => '+1'.random_int(2000000000, 9999999999),
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
        ]);

        $this->actingAs($other, 'customer');

        $this->post('customer/address/delete', ['id' => $address->id]);
        $this->post('customer/tickets/delete/'.$ticket->id);
        $this->post('customer/tickets/close/'.$ticket->id);

        $this->assertNotNull(ShippingAddress::query()->find($address->id));
        $this->assertSame('open', SupportTicket::query()->find($ticket->id)->status);
    }

    public function test_a_guest_cannot_open_a_ticket(): void
    {
        $subject = 'Guest ticket '.Str::random(8);

        $this->post('customer/tickets/submit', [
            'ticket_subject' => $subject,
            'ticket_type' => 'Website problem',
            'ticket_priority' => 'low',
            'ticket_description' => 'Opened without signing in',
        ])->assertRedirect();

        $this->assertNull(SupportTicket::query()->where('subject', $subject)->first());
    }

    public function test_owner_can_delete_the_account_with_post(): void
    {
        $this->actingAs($this->owner, 'customer')
            ->post('customer/profile/delete/'.$this->owner->id)
            ->assertRedirect();

        $this->assertNull(User::query()->find($this->owner->id));
    }

    public function test_owner_can_clear_restock_requests_with_post(): void
    {
        $this->actingAs($this->owner, 'customer')
            ->post('customer/restock-requests/delete')
            ->assertRedirect();
    }

    public function test_logout_with_post_signs_the_customer_out(): void
    {
        $this->actingAs($this->owner, 'customer')
            ->post('customer/auth/logout')
            ->assertRedirect();

        $this->assertGuest('customer');
    }

    public function test_cart_remove_all_and_coupon_remove_work_with_post(): void
    {
        $this->actingAs($this->owner, 'customer');

        $this->post('cart/remove-all')->assertRedirect();
        $this->post('coupon/remove')->assertRedirect();
    }

    public function test_theme_markup_has_no_link_left_for_these_routes(): void
    {
        $files = collect(['resources/themes/default', 'resources/themes/theme_aster'])
            ->flatMap(fn (string $dir) => File::allFiles(base_path($dir)))
            ->filter(fn ($file) => str_ends_with($file->getFilename(), '.blade.php'));

        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $content = $file->getContents();

            foreach (self::ROUTE_NAMES as $name) {
                $this->assertDoesNotMatchRegularExpression(
                    '/href\s*=\s*["\']\{\{\s*route\(\s*\''.preg_quote($name, '/').'\'/',
                    $content,
                    $file->getRelativePathname().' links to '.$name,
                );
            }
        }
    }
}
