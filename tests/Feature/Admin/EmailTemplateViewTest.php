<?php

namespace Tests\Feature\Admin;

use App\Enums\EmailTemplateKey;
use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class EmailTemplateViewTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const VIEW_ROUTE = 'admin.settings.system-setup.email-templates.view';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->applyHttpViewSettings();
    }

    public function test_a_known_template_opens(): void
    {
        $this->actingAs($this->superAdmin(), 'admin')
            ->withSession(['local' => 'en'])
            ->get(route(self::VIEW_ROUTE, ['admin', EmailTemplateKey::ORDER_RECEIVED]))
            ->assertOk();
    }

    public function test_an_unknown_user_type_is_not_found(): void
    {
        $this->actingAs($this->superAdmin(), 'admin')
            ->get(route(self::VIEW_ROUTE, ['unknown', EmailTemplateKey::ORDER_RECEIVED]))
            ->assertNotFound();
    }

    public function test_a_template_outside_the_user_type_is_not_found(): void
    {
        $this->actingAs($this->superAdmin(), 'admin')
            ->get(route(self::VIEW_ROUTE, ['admin', 'unknown-template']))
            ->assertNotFound();
    }

    private function superAdmin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
    }
}
