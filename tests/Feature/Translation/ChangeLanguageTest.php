<?php

namespace Tests\Feature\Translation;

use Devrabiul\ToastMagic\ToastMagic;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ChangeLanguageTest extends TestCase
{
    private const INACTIVE_LANGUAGE = 'zz';

    private const SESSION_LANGUAGE_URI = '/testing/change-language/session-language';

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->get(self::SESSION_LANGUAGE_URI, fn (): array => [
            'local' => session('local'),
            'direction' => session('direction'),
        ]);
    }

    public function test_an_active_language_is_applied(): void
    {
        $activeLanguage = getSystemDefaultLanguage();

        $this->postJson(route('change-language'), ['language_code' => $activeLanguage])
            ->assertOk()
            ->assertSessionHas('local', $activeLanguage);
    }

    public function test_an_inactive_language_is_rejected_with_a_reason_and_the_current_language_is_kept(): void
    {
        $currentLanguage = getSystemDefaultLanguage();

        $this->withSession(['local' => $currentLanguage])
            ->postJson(route('change-language'), ['language_code' => self::INACTIVE_LANGUAGE])
            ->assertUnprocessable()
            ->assertJson(['message' => translate('This language is no longer active, so it was not applied')])
            ->assertSessionHas('local', $currentLanguage)
            ->assertSessionHas(ToastMagic::SESSION_KEY);
    }

    public function test_a_session_left_on_an_inactive_language_falls_back_to_the_default_before_the_page_renders(): void
    {
        $defaultLanguage = getSystemDefaultLanguage();

        $this->withSession(['local' => self::INACTIVE_LANGUAGE, 'direction' => 'rtl'])
            ->get(self::SESSION_LANGUAGE_URI)
            ->assertOk()
            ->assertExactJson([
                'local' => $defaultLanguage,
                'direction' => getLanguageDirection($defaultLanguage),
            ]);
    }
}
