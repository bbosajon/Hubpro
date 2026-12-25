<?php

namespace Tests\Unit;

use App\Http\Requests\Admin\Setting\Website\SocialMediaAddRequest;
use App\Http\Requests\Admin\Setting\Website\SocialMediaUpdateRequest;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class SocialMediaLinkRuleTest extends TestCase
{
    public function test_a_social_media_link_must_be_a_web_address(): void
    {
        foreach ([SocialMediaAddRequest::class, SocialMediaUpdateRequest::class] as $requestClass) {
            $linkRule = ['link' => (new $requestClass)->rules()['link']];

            $this->assertTrue(Validator::make(['link' => 'https://facebook.com/6valley'], $linkRule)->passes());
            $this->assertTrue(Validator::make(['link' => 'javascript:alert(1)'], $linkRule)->fails());
            $this->assertTrue(Validator::make(['link' => 'data:text/html,hi'], $linkRule)->fails());
        }
    }
}
