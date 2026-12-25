<?php

namespace Tests\Feature\Api\V6;

use App\Enums\AuthErrorCode;
use App\Models\ErpApiToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Tests\TestCase;

class ErpTokenAuthTest extends TestCase
{
    use DatabaseTransactions;

    private const PING_URI = 'api/v6/erp/ping';

    public function test_missing_credentials_answer_the_v6_token_not_provided_envelope_in_erp_wording(): void
    {
        $response = $this->getJson(self::PING_URI);

        $response->assertStatus(401)
            ->assertHeader('WWW-Authenticate', 'Bearer')
            ->assertJsonPath('identical_code', 'token_not_provided_401')
            ->assertJsonPath('content', null)
            ->assertJsonPath('message', translate('ERP API key and secret are required'))
            ->assertJsonPath('errors.0.error_code', AuthErrorCode::UNAUTHENTICATED)
            ->assertJsonPath('errors.0.message', translate('ERP API key and secret are required'))
            ->assertJsonMissingPath('errors.0.code');
    }

    public function test_a_wrong_secret_answers_the_v6_token_invalid_envelope_in_erp_wording(): void
    {
        $token = $this->createToken(secret: Str::random(64));

        $response = $this->getJson(self::PING_URI, [
            'X-API-KEY' => $token->api_key,
            'X-API-SECRET' => Str::random(64),
        ]);

        $response->assertStatus(401)
            ->assertHeader('WWW-Authenticate', 'Bearer')
            ->assertJsonPath('identical_code', 'token_invalid_401')
            ->assertJsonPath('message', translate('ERP API key or secret is not valid'))
            ->assertJsonPath('errors.0.error_code', AuthErrorCode::INVALID_CREDENTIALS);
    }

    public function test_a_revoked_token_answers_the_v6_token_invalid_envelope(): void
    {
        $secret = Str::random(64);
        $token = $this->createToken(secret: $secret, isActive: false);

        $this->getJson(self::PING_URI, ['Authorization' => 'Bearer '.$token->api_key, 'X-API-SECRET' => $secret])
            ->assertStatus(401)
            ->assertJsonPath('identical_code', 'token_invalid_401')
            ->assertJsonPath('message', translate('ERP API key or secret is not valid'));
    }

    public function test_valid_credentials_reach_the_controller(): void
    {
        $secret = Str::random(64);
        $token = $this->createToken(secret: $secret);

        $this->getJson(self::PING_URI, ['X-API-KEY' => $token->api_key, 'X-API-SECRET' => $secret])
            ->assertOk()
            ->assertJsonPath('content.data.token_name', $token->name);
    }

    private function createToken(string $secret, bool $isActive = true): ErpApiToken
    {
        return ErpApiToken::query()->create([
            'name' => 'ERP auth test '.Str::random(6),
            'api_key' => Str::random(48),
            'api_secret' => Crypt::encryptString($secret),
            'is_active' => $isActive,
        ]);
    }
}
