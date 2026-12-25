<?php

namespace App\Services\New\Auth;

use App\Services\BaseService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

abstract class AuthService extends BaseService
{
    public const REASON_INVALID_CREDENTIALS = 'invalid_credentials';

    public const REASON_INACTIVE = 'inactive';

    public const REASON_PENDING_APPROVAL = 'pending_approval';

    public const REASON_NOT_APPROVED = 'not_approved';

    private const THROTTLE_KEY_PREFIX = 'v6-login';

    private const BLOCK_KEY_SUFFIX = ':blocked';

    private const FAILURE_COUNT_WINDOW_SECONDS = 86400;

    private const UNKNOWN_ACCOUNT_PASSWORD_HASH = '$2y$10$IV8QOid1lpbgQ6Mw023ywOxLf0oj7y6jLiBTw2UHYSnvNsIIj6XSy';

    /**
     * @return array<int, string>
     */
    abstract protected function identityColumns(): array;

    abstract public function userType(): string;

    abstract public function accountStatusReason(Model $account): ?string;

    public function findByIdentity(string $identity, array $relations = [], mixed $ignoreId = null): ?Model
    {
        $columns = $this->identityColumns();
        $matched = $this->columnForIdentity($identity, $columns);

        return $this->query()
            ->with($relations)
            ->where(function ($query) use ($identity, $matched, $columns): void {
                foreach ($matched === null ? $columns : [$matched] as $column) {
                    $query->orWhere($column, $identity);
                }
            })
            ->when($ignoreId !== null, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->first();
    }

    public function identityExists(string $identity, mixed $ignoreId = null): bool
    {
        return $this->findByIdentity(identity: $identity, ignoreId: $ignoreId) !== null;
    }

    public function verifyPassword(?Model $account, string $password): bool
    {
        if ($account === null) {
            Hash::check($password, self::UNKNOWN_ACCOUNT_PASSWORD_HASH);

            return false;
        }

        return Hash::check($password, (string) $account->password);
    }

    public function updatePassword(mixed $id, string $password): bool
    {
        return (bool) $this->query()->where('id', $id)->update([
            'password' => bcrypt(str_replace(' ', '', $password)),
        ]);
    }

    public function secondsUntilLoginAllowed(string $identity, ?Model $account, int $maxAttempts, int $blockSeconds): int
    {
        $blockKey = $this->throttleKey($identity).self::BLOCK_KEY_SUFFIX;

        return RateLimiter::attempts($blockKey) > 0 ? max(1, RateLimiter::availableIn($blockKey)) : 0;
    }

    public function registerLoginFailure(string $identity, ?Model $account, int $maxAttempts, int $blockSeconds): void
    {
        if ($maxAttempts <= 0 || $blockSeconds <= 0) {
            return;
        }

        $key = $this->throttleKey($identity);

        if (RateLimiter::hit($key, self::FAILURE_COUNT_WINDOW_SECONDS) < $maxAttempts) {
            return;
        }

        RateLimiter::clear($key);
        RateLimiter::hit($key.self::BLOCK_KEY_SUFFIX, $blockSeconds);
    }

    public function clearLoginFailures(string $identity, ?Model $account): void
    {
        $key = $this->throttleKey($identity);

        RateLimiter::clear($key);
        RateLimiter::clear($key.self::BLOCK_KEY_SUFFIX);
    }

    protected function throttleKey(string $identity): string
    {
        return self::THROTTLE_KEY_PREFIX.':'.$this->userType().':'.hash('sha256', $identity);
    }

    private function columnForIdentity(string $identity, array $columns): ?string
    {
        $isEmail = filter_var($identity, FILTER_VALIDATE_EMAIL) !== false;

        foreach ($columns as $column) {
            if ($isEmail === ($column === 'email')) {
                return $column;
            }
        }

        return null;
    }
}
