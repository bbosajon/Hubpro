<?php

namespace Tests\Feature\Security;

use App\Http\Requests\Customer\Page\ShowRequest;
use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class BusinessPagePreviewTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_an_inactive_page_is_previewed_only_by_a_signed_in_admin(): void
    {
        $slug = 'qa-hidden-page-'.Str::lower(Str::random(8));
        DB::table('business_pages')->insert([
            'title' => 'Hidden page',
            'slug' => $slug,
            'description' => 'Not published yet',
            'status' => 0,
            'default_status' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->get(route('business-page.view', ['slug' => $slug, 'source' => 'admin']))
            ->assertRedirect(route('home'));

        $guestRequest = ShowRequest::create('/business-page/'.$slug, 'GET', ['source' => 'admin']);
        $this->assertFalse($guestRequest->isAdminPreview());

        $admin = new Admin;
        $admin->forceFill(['id' => 999101, 'admin_role_id' => 1]);
        $this->actingAs($admin, 'admin');
        $this->assertTrue(ShowRequest::create('/business-page/'.$slug, 'GET', ['source' => 'admin'])->isAdminPreview());
    }
}
