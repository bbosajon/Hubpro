<?php

namespace Tests\Feature\Api\V6;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Concerns\PinsActiveLanguages;
use Tests\TestCase;

class UnauthenticatedMessageLanguageTest extends TestCase
{
    use DatabaseTransactions;
    use PinsActiveLanguages;

    public function test_an_expired_session_is_explained_in_the_language_of_the_lang_header(): void
    {
        $this->activateLanguages(codes: ['bn']);

        $bangla = (include resource_path('lang/bn/messages.php'))['Your session has expired. Please log in again'];
        $english = 'Your session has expired. Please log in again';

        $this->getJson('api/v6/customer/chats', ['lang' => 'bn', 'Authorization' => 'Bearer revoked-token'])
            ->assertUnauthorized()
            ->assertJsonPath('message', $bangla);

        $this->getJson('api/v6/customer/chats', ['lang' => 'en', 'Authorization' => 'Bearer revoked-token'])
            ->assertUnauthorized()
            ->assertJsonPath('message', $english);
    }
}
