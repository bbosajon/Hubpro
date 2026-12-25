<?php

namespace App\Services\New;

use App\Enums\ConnectionTestOutcome;
use App\Models\ErpApiToken;
use App\Services\BaseService;
use App\Support\PublicUrlGuard;
use App\Traits\ConnectionTestCheckTrait;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;

class ErpApiTokenService extends BaseService
{
    use ConnectionTestCheckTrait;

    public const CHECK_ADDRESS = 'address';

    public const CHECK_REACHED = 'reached';

    public const CHECK_ACCEPTED = 'accepted';

    private const PING_EVENT = 'ping';

    private const HTTPS_PORT = 443;

    public const SORT_LATEST = 'latest';

    public const SORT_OLDEST = 'oldest';

    public function __construct(ErpApiToken $erpApiToken)
    {
        parent::__construct($erpApiToken);
    }

    public function getList(
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        array $relations = [],
        array $withCount = [],
        array $filters = [],
        ?string $sortBy = null,
    ): Collection|LengthAwarePaginator {
        $query = $this->query()
            ->with($relations)
            ->withCount($withCount)
            ->when($searchValue, fn (Builder $builder) => $builder->where(function (Builder $inner) use ($searchValue): void {
                $inner->where('name', 'like', "%{$searchValue}%")
                    ->orWhere('api_key', $searchValue);
            }));

        match ($sortBy) {
            self::SORT_OLDEST => $query->oldest(),
            default => $query->latest(),
        };

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function findBy(array $params, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->where($params)->first();
    }

    public function findActiveByApiKey(string $apiKey): ?Model
    {
        return $this->query()->active()->where('api_key', $apiKey)->first();
    }

    public function recordUsage(Model $token): void
    {
        $token->forceFill(['last_used_at' => now()])->saveQuietly();
    }

    public function create(array $data): ?Model
    {
        return $this->query()->create([
            'name' => $data['name'] ?? null,
            'api_key' => $data['api_key'],
            'api_secret' => Crypt::encryptString($data['api_secret']),
            'webhook_url' => $data['webhook_url'] ?? null,
        ]);
    }

    public function update(mixed $id, array $data): ?Model
    {
        $token = $this->query()->find($id);

        if ($token === null) {
            return null;
        }

        $token->update(array_filter([
            'name' => $data['name'] ?? null,
            'webhook_url' => $data['webhook_url'] ?? null,
            'last_used_at' => $data['last_used_at'] ?? null,
            'webhook_last_dispatched_at' => $data['webhook_last_dispatched_at'] ?? null,
        ], static fn ($value) => $value !== null));

        return $token->refresh();
    }

    public function updateStatus(mixed $id, bool $status): bool
    {
        return (bool) $this->query()->where('id', $id)->update(['is_active' => $status]);
    }

    public function delete(mixed $id): bool
    {
        $token = $this->query()->find($id);

        return $token !== null && (bool) $token->delete();
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    public function testWebhookUrl(string $url): array
    {
        $checkOrder = [self::CHECK_ADDRESS, self::CHECK_REACHED, self::CHECK_ACCEPTED];
        $target = PublicUrlGuard::pinTarget(url: $url);

        if ($target === null) {
            return $this->orderedConnectionTestResult(checkOrder: $checkOrder, reason: ConnectionTestOutcome::REASON_HOST_NOT_ALLOWED, failedCheck: self::CHECK_ADDRESS);
        }

        $address = str_contains($target['address'], ':') ? '['.$target['address'].']' : $target['address'];
        $port = (int) (parse_url($url, PHP_URL_PORT) ?: self::HTTPS_PORT);

        try {
            $response = $this->connectionTestClient()
                ->withOptions(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:{$port}:{$address}"]]])
                ->withHeaders(['X-Webhook-Event' => self::PING_EVENT])
                ->post($url, ['event' => self::PING_EVENT, 'data' => []]);
        } catch (ConnectionException) {
            return $this->orderedConnectionTestResult(checkOrder: $checkOrder, reason: ConnectionTestOutcome::REASON_HOST_UNREACHABLE, failedCheck: self::CHECK_REACHED);
        }

        if ($response->serverError() || $response->redirect()) {
            return $this->orderedConnectionTestResult(checkOrder: $checkOrder, reason: ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE, failedCheck: self::CHECK_ACCEPTED);
        }

        $result = $this->orderedConnectionTestResult(checkOrder: $checkOrder);

        if ($response->clientError()) {
            $result['checks'][self::CHECK_ACCEPTED] = ConnectionTestOutcome::STATE_WARNING;
        }

        return $result;
    }
}
