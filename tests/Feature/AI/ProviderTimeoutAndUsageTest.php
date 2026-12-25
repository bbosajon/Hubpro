<?php

namespace Tests\Feature\AI;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\AI\AIProviders\AIProviderManager;
use Modules\AI\AIProviders\ClaudeProvider;
use Modules\AI\app\Models\AISettingLog;
use Modules\AI\app\Services\New\AISettingService;
use Tests\TestCase;

class ProviderTimeoutAndUsageTest extends TestCase
{
    use DatabaseTransactions;

    private const TITLE_AUTO_FILL_URI = 'api/v3/seller/product/title-auto-fill';

    private const TIMEOUT_MESSAGE = 'cURL error 28: Connection timed out';

    private int $sellerId;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $sellerId = DB::table('sellers')->orderBy('id')->value('id');

        if ($sellerId === null) {
            $this->markTestSkipped('No seller in the test database.');
        }

        $this->sellerId = (int) $sellerId;
        $this->token = Str::random(50);

        DB::table('sellers')->where('id', $this->sellerId)->update(['auth_token' => hash('sha256', $this->token)]);
        AISettingLog::where('seller_id', $this->sellerId)->delete();

        $aiSettingService = app(AISettingService::class);
        $aiSettingService->updateWhere(params: [['status', '=', 1]], data: ['status' => 0]);
        $aiSettingService->create(data: [
            'ai_name' => 'Claude',
            'api_key' => 'test-key',
            'generate_limit' => 10,
            'image_upload_limit' => 10,
            'status' => 1,
        ]);
    }

    public function test_frozen_endpoint_answers_a_timeout_with_the_previous_500_body_and_counts_nothing(): void
    {
        Http::fake(fn () => throw new ConnectionException(self::TIMEOUT_MESSAGE));

        $this->requestTitleAutoFill()
            ->assertStatus(500)
            ->assertExactJson(['success' => false, 'message' => 'Something went wrong. Please try again', 'data' => []]);

        $this->assertSame(0, $this->generatedCount());
    }

    public function test_frozen_endpoint_answers_a_failed_provider_response_as_before_and_counts_nothing(): void
    {
        Http::fake(['*' => Http::response(['error' => 'overloaded'], 529)]);

        $this->requestTitleAutoFill()
            ->assertStatus(200)
            ->assertExactJson(['success' => true, 'message' => 'Title generated successfully', 'data' => '']);

        $this->assertSame(0, $this->generatedCount());
    }

    public function test_frozen_endpoint_counts_a_successful_generation_once(): void
    {
        Http::fake(['*' => Http::response(['content' => [['type' => 'text', 'text' => 'Cotton Summer T-Shirt']]], 200)]);

        $this->requestTitleAutoFill()->assertOk()->assertJsonPath('success', true);

        $this->assertSame(1, $this->generatedCount());
    }

    public function test_manager_lets_the_connection_exception_reach_the_caller_unchanged(): void
    {
        request()->attributes->set('seller', (object) ['id' => $this->sellerId]);
        Http::fake(fn () => throw new ConnectionException(self::TIMEOUT_MESSAGE));

        $this->expectException(ConnectionException::class);
        $this->expectExceptionCode(0);

        (new AIProviderManager([new ClaudeProvider]))->generate(prompt: 'hello');
    }

    public function test_claude_request_carries_configured_timeouts(): void
    {
        config(['ai.connect_timeout' => 3.0, 'ai.request_timeout' => 17.0, 'ai.image_request_timeout' => 29.0]);
        $recordedTimeouts = [];
        Http::fake(function (Request $request, array $options) use (&$recordedTimeouts) {
            $recordedTimeouts[] = [(float) $options['connect_timeout'], (float) $options['timeout']];

            return Http::response(['content' => [['type' => 'text', 'text' => 'ok']]], 200);
        });

        $provider = new ClaudeProvider;
        $provider->setApiKey('test-key');
        $provider->generate(prompt: 'hello');
        $provider->generate(prompt: 'hello', imageUrl: 'https://example.com/image.png');

        $this->assertSame([[3.0, 17.0], [3.0, 29.0]], $recordedTimeouts);
    }

    private function requestTitleAutoFill(): TestResponse
    {
        return $this->postJson(
            self::TITLE_AUTO_FILL_URI,
            ['name' => 'Cotton summer t-shirt', 'langCode' => 'en'],
            ['Authorization' => 'Bearer '.$this->token],
        );
    }

    private function generatedCount(): int
    {
        return (int) AISettingLog::where('seller_id', $this->sellerId)->value('total_generated_count');
    }
}
