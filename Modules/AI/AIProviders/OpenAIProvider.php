<?php

namespace Modules\AI\AIProviders;

use App\Enums\ConnectionTestOutcome;
use App\Traits\ConnectionTestCheckTrait;
use GuzzleHttp\Client;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Modules\AI\app\Contracts\AIProviderInterface;
use OpenAI;

class OpenAIProvider implements AIProviderInterface
{
    use ConnectionTestCheckTrait;

    public const CHECK_API_KEY = 'api_key';

    public const CHECK_ORGANIZATION = 'organization';

    public const CHECK_MODEL = 'model';

    public const MODEL = 'gpt-4o';

    private const MODEL_URL = 'https://api.openai.com/v1/models/';

    protected string $apiKey;

    protected ?string $organization = null;

    public function getName(): string
    {
        return 'OpenAI';
    }

    public function setApiKey($apikey): void
    {
        $this->apiKey = $apikey;
    }

    public function setOrganization($organization): void
    {
        $this->organization = $organization;
    }

    public function generate(string $prompt, ?string $imageUrl = null, array $options = []): string
    {
        $client = OpenAI::factory()
            ->withApiKey($this->apiKey)
            ->withOrganization($this->organization)
            ->withHttpClient(new Client([
                'connect_timeout' => config('ai.connect_timeout'),
                'timeout' => empty($imageUrl) ? config('ai.request_timeout') : config('ai.image_request_timeout'),
            ]))
            ->make();
        $content = [['type' => 'text', 'text' => $prompt]];

        if (! empty($imageUrl)) {
            $content[] = ['type' => 'image_url', 'image_url' => ['url' => $imageUrl]];
        }

        $response = $client->chat()->create([
            'model' => self::MODEL,
            'messages' => [['role' => 'user', 'content' => $content]],
            'temperature' => 0.3,
        ]);

        return $response->choices[0]->message->content;
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    public function testCredentials(): array
    {
        try {
            $response = Http::connectTimeout(ConnectionTestOutcome::CONNECT_TIMEOUT_SECONDS)
                ->timeout(ConnectionTestOutcome::REQUEST_TIMEOUT_SECONDS)
                ->withToken($this->apiKey)
                ->withHeaders(array_filter(['OpenAI-Organization' => $this->organization]))
                ->get(self::MODEL_URL.self::MODEL);
        } catch (ConnectionException) {
            return $this->credentialTestResult(reason: ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE, failedCheck: self::CHECK_API_KEY);
        }

        if ($response->successful()) {
            $result = $this->credentialTestResult(reason: null, failedCheck: null);

            if (blank($this->organization)) {
                $result['checks'][self::CHECK_ORGANIZATION] = ConnectionTestOutcome::STATE_NOT_CHECKED;
            }

            return $result;
        }

        return $this->credentialFailureResult(response: $response);
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    private function credentialFailureResult(Response $response): array
    {
        $errorText = strtolower((string) $response->json('error.code').' '.(string) $response->json('error.message'));

        return match (true) {
            $response->status() === 401 && str_contains($errorText, 'organization') => $this->credentialTestResult(reason: ConnectionTestOutcome::REASON_INVALID_CREDENTIALS, failedCheck: self::CHECK_ORGANIZATION),
            $response->status() === 401 => $this->credentialTestResult(reason: ConnectionTestOutcome::REASON_INVALID_CREDENTIALS, failedCheck: self::CHECK_API_KEY),
            $response->status() === 403 => $this->credentialTestResult(reason: ConnectionTestOutcome::REASON_PERMISSION_DENIED, failedCheck: self::CHECK_API_KEY),
            $response->status() === 404 => $this->credentialTestResult(reason: ConnectionTestOutcome::REASON_PERMISSION_DENIED, failedCheck: self::CHECK_MODEL),
            $response->status() === 429 => $this->credentialTestResult(reason: ConnectionTestOutcome::REASON_QUOTA_EXCEEDED, failedCheck: self::CHECK_MODEL),
            $response->serverError() => $this->credentialTestResult(reason: ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE, failedCheck: self::CHECK_API_KEY),
            default => $this->credentialTestResult(reason: ConnectionTestOutcome::REASON_UNKNOWN, failedCheck: self::CHECK_API_KEY),
        };
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    private function credentialTestResult(?string $reason, ?string $failedCheck): array
    {
        return $this->orderedConnectionTestResult(
            checkOrder: [self::CHECK_API_KEY, self::CHECK_ORGANIZATION, self::CHECK_MODEL],
            reason: $reason,
            failedCheck: $failedCheck,
        );
    }
}
