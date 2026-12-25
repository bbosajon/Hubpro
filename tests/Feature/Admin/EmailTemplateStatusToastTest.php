<?php

namespace Tests\Feature\Admin;

use App\Http\Requests\Admin\Setting\System\EmailTemplateStatusUpdateRequest;
use App\Models\Admin;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class EmailTemplateStatusToastTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const LOCALES = ['base', 'en', 'ar', 'bn', 'es', 'hi'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_turning_a_template_off_and_on_answers_a_fixed_translated_message(): void
    {
        $template = $this->requireFixture(DB::table('email_templates')->orderBy('id')->first(), 'email template');
        $url = route('admin.settings.system-setup.email-templates.update-status', [$template->template_name, $template->user_type]);

        $this->actingAs($this->admin(), 'admin')
            ->postJson($url)
            ->assertOk()
            ->assertJsonPath('message', translate('This email is turned off'));
        $this->assertSame(0, (int) DB::table('email_templates')->where('id', $template->id)->value('status'));

        $this->actingAs($this->admin(), 'admin')
            ->postJson($url, ['status' => 1])
            ->assertOk()
            ->assertJsonPath('message', translate('This email is turned on'));
        $this->assertSame(1, (int) DB::table('email_templates')->where('id', $template->id)->value('status'));
    }

    public function test_the_controller_builds_no_translation_key_from_the_template_name(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/Admin/EmailTemplatesController.php'));

        $this->assertStringNotContainsString('_mail_is_on', $source);
        $this->assertStringNotContainsString('translate($messageKey)', $source);
    }

    public function test_both_messages_are_translated_in_every_locale(): void
    {
        foreach (self::LOCALES as $locale) {
            $messages = require resource_path('lang/'.$locale.'/messages.php');

            foreach (['This email is turned on', 'This email is turned off'] as $key) {
                $this->assertArrayHasKey($key, $messages, $locale);

                if (! in_array($locale, ['base', 'en'], true)) {
                    $this->assertNotSame($key, $messages[$key], $locale);
                }
            }
        }
    }

    public function test_the_status_switch_value_is_read_as_on_or_off_over_http(): void
    {
        $template = $this->requireFixture(DB::table('email_templates')->orderBy('id')->first(), 'email template');
        $url = route('admin.settings.system-setup.email-templates.update-status', [$template->template_name, $template->user_type]);

        foreach ([['status' => 'on'], ['status' => '0'], ['status' => 'true'], []] as $index => $payload) {
            $this->actingAs($this->admin(), 'admin')->postJson($url, $payload)->assertOk();

            $this->assertSame([1, 0, 1, 0][$index], (int) DB::table('email_templates')->where('id', $template->id)->value('status'), json_encode($payload));
        }
    }

    public function test_the_status_rules_word_a_value_that_is_not_on_or_off_with_a_translated_message(): void
    {
        $request = new EmailTemplateStatusUpdateRequest;
        $validator = Validator::make(['status' => 'sometimes'], $request->rules(), $request->messages());

        $this->assertTrue($validator->fails());
        $this->assertSame(translate('This setting can only be turned on or off'), $validator->errors()->first('status'));
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
    }
}
