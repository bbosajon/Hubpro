<?php

namespace App\Services\New;

use App\Models\DigitalProductOtpVerification;
use App\Services\BaseService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class DigitalProductOtpVerificationService extends BaseService
{
    public const REASON_INCORRECT = 'incorrect';

    public const REASON_LOCKED = 'locked';

    private const RESEND_TIME_SETTING = 'otp_resend_time';

    private const CODE_MIN = 100000;

    private const CODE_MAX = 999999;

    private const CODE_LIFETIME_MINUTES = 10;

    private const MAX_HIT_SETTING = 'maximum_otp_hit';

    private const BLOCK_TIME_SETTING = 'temporary_block_time';

    private const DEFAULT_MAX_HIT = 5;

    private const DEFAULT_BLOCK_SECONDS = 600;

    public function __construct(DigitalProductOtpVerification $digitalProductOtpVerification)
    {
        parent::__construct($digitalProductOtpVerification);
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
            ->when($searchValue, fn (Builder $builder) => $builder->where('identity', 'like', "%{$searchValue}%"))
            ->latest();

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
        $query = $this->query()->with($relations);

        $this->applyFilters($query, $params);

        return $query->first();
    }

    public function findLatestByIdentity(int|string $orderDetailId, ?string $email, ?string $phone): ?Model
    {
        return $this->query()
            ->where('order_details_id', $orderDetailId)
            ->where(fn (Builder $inner) => $inner->where('identity', $email)->orWhere('identity', $phone))
            ->latest()
            ->first();
    }

    public function create(array $data): ?Model
    {
        return $this->query()->create($data);
    }

    public function update(mixed $id, array $data): ?Model
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return null;
        }

        $record->update($data);

        return $record->refresh();
    }

    public function updateBy(array $params, array $data): ?Model
    {
        $record = $this->findBy(params: $params);

        return $record === null ? null : $this->update(id: $record->id, data: $data);
    }

    public function generateCode(): int
    {
        return random_int(self::CODE_MIN, self::CODE_MAX);
    }

    public function verifyCode(int|string $orderDetailId, string $token): ?string
    {
        $this->releaseExpiredBlock(orderDetailId: $orderDetailId);

        if ($this->getBlockedSeconds(orderDetailId: $orderDetailId) > 0) {
            return self::REASON_LOCKED;
        }

        $matches = $this->query()
            ->where('order_details_id', $orderDetailId)
            ->where('token', $token)
            ->where('expires_at', '>', now())
            ->exists();

        if (! $matches) {
            $this->registerFailure(orderDetailId: $orderDetailId);

            return self::REASON_INCORRECT;
        }

        return null;
    }

    public function getBlockedSeconds(int|string $orderDetailId): int
    {
        $blockedAt = $this->query()
            ->where('order_details_id', $orderDetailId)
            ->where('is_temp_blocked', 1)
            ->max('temp_block_time');

        if ($blockedAt === null) {
            return 0;
        }

        $remaining = $this->getBlockSeconds() - Carbon::parse($blockedAt)->diffInSeconds(now(), false);

        return $remaining > 0 ? (int) ceil($remaining) : 0;
    }

    public function clearFailures(int|string $orderDetailId): void
    {
        $this->query()->where('order_details_id', $orderDetailId)->update([
            'otp_hit_count' => 0,
            'is_temp_blocked' => 0,
            'temp_block_time' => null,
        ]);
    }

    private function registerFailure(int|string $orderDetailId): void
    {
        $this->query()->where('order_details_id', $orderDetailId)->increment('otp_hit_count');

        $hits = (int) $this->query()->where('order_details_id', $orderDetailId)->max('otp_hit_count');

        if ($hits >= $this->getMaxHits()) {
            $this->query()->where('order_details_id', $orderDetailId)->update([
                'is_temp_blocked' => 1,
                'temp_block_time' => now(),
            ]);
        }
    }

    private function releaseExpiredBlock(int|string $orderDetailId): void
    {
        $isBlocked = $this->query()->where('order_details_id', $orderDetailId)->where('is_temp_blocked', 1)->exists();

        if ($isBlocked && $this->getBlockedSeconds(orderDetailId: $orderDetailId) === 0) {
            $this->clearFailures(orderDetailId: $orderDetailId);
        }
    }

    private function getMaxHits(): int
    {
        $configured = (int) getWebConfig(name: self::MAX_HIT_SETTING);

        return $configured > 0 ? $configured : self::DEFAULT_MAX_HIT;
    }

    private function getBlockSeconds(): int
    {
        $configured = (int) getWebConfig(name: self::BLOCK_TIME_SETTING);

        return $configured > 0 ? $configured : self::DEFAULT_BLOCK_SECONDS;
    }

    public function storeTokenForIdentities(int|string $orderDetailId, array $identities, int $token): void
    {
        $tokenData = [
            'order_details_id' => $orderDetailId,
            'token' => $token,
            'expires_at' => now()->addMinutes(self::CODE_LIFETIME_MINUTES),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        foreach ($identities as $identity) {
            $this->query()->updateOrInsert(['identity' => $identity, 'order_details_id' => $orderDetailId], $tokenData);
        }
    }

    public function getResendWaitSeconds(?Model $latestToken): float|int
    {
        $resendIntervalSeconds = getWebConfig(name: self::RESEND_TIME_SETTING) ?? 1;

        if ($latestToken === null || Carbon::parse($latestToken->created_at)->diffInSeconds() >= $resendIntervalSeconds) {
            return 0;
        }

        return $resendIntervalSeconds - Carbon::parse($latestToken->created_at)->diffInSeconds();
    }

    public function getResendCountdownSeconds(Model $storedToken): float|int
    {
        $resendTime = getWebConfig(name: self::RESEND_TIME_SETTING) > 0 ? getWebConfig(name: self::RESEND_TIME_SETTING) : 0;
        $resendAvailableAt = Carbon::parse($storedToken->created_at)->addSeconds((int) $resendTime);

        return $resendAvailableAt > Carbon::now() ? Carbon::now()->diffInSeconds($resendAvailableAt) : 0;
    }

    public function delete(mixed $id): bool
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return false;
        }

        return (bool) $record->delete();
    }

    public function deleteBy(array $params): int
    {
        $query = $this->query();

        $this->applyFilters($query, $params);

        return $query->delete();
    }
}
